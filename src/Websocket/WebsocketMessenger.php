<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Websocket;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use Mercurius\Messenger\Attachment;
use Mercurius\Messenger\AttachmentKind;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\AnswerStreamMessenger;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\SessionStatus;
use Mercurius\Messenger\SessionStatusMessenger;
use Mercurius\Messenger\StepState;
use Mercurius\Messenger\ContactMessenger;
use Mercurius\Messenger\FileUploads;
use Mercurius\Messenger\Formatting;
use Mercurius\Messenger\LocationMessenger;
use Mercurius\Messenger\PollMessenger;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\MediaKind;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SendResult;

/**
 * A channel of JSON frames over WebSocket, frames both ways. Every member has a personal chat (`ws:p<n>`); the
 * application authenticates the client, attaches its connection under that address and passes the frames it
 * receives to `receive()`. A member may also write in app chats (`ws:c<n>`, private or shared): the audience
 * resolver tells which personal addresses a frame of such a chat goes to. What is sent while nobody is connected
 * under an address waits in a bounded outbox of that address.
 *
 * Every frame of a chat carries `chat` and `seq` (its number in the chat) and is kept in an `EventRing`, so a client
 * that reconnects asks `since()` for what it missed. Three frames are not chat events and carry `chat` without
 * `seq`: the receipt `ack` and the `answer` to a press go only to the sender's own connections, `typing` to every
 * address of the chat but never into the ring or the history. A repeated `client_id` gets the first receipt again
 * instead of a second message.
 *
 * To the client: `message` (id, text, parse_mode, buttons, reply_to), `edit`, `delete`, `answer` (to a press),
 * `file` (with its `kind`), `location`, `contact`, `poll`, `typing`, `ack` (the id of the client's message, `chat`,
 * `clientId`), `transcript` (message, file, text — what a voice of a member's message said), and
 * the answer as it is written: `stream.start` / `stream.delta` (stream, text), `stream.step` (stream, step, title,
 * state), `stream.stop` (stream, text, message — the id of the message the stream became) and `status` (working or
 * idle). They are chat events like the others: numbered, kept in the ring and recorded.
 * From the client: `message` (chat, client_id, text, reply_to, quote — the piece of the replied message the member
 * selected, files: [{name, mime, content_base64}] or [{file_id}] — a
 * file that came apart, see `keepUpload()`; a sound may add `voice: true` — the client's recorded voice — and `duration`
 * in seconds) and `callback` (chat, data, message_id); without `chat` the frame belongs to the personal chat.
 *
 * The application also shows its clients the places of other messengers: `publish()` makes an event of such a chat,
 * numbered and replayable like the others, and `takeUpload()` hands it an upload to send there.
 *
 * spec: brief/client-app.md#чаты-клиентского-приложения
 * spec: brief/client-app.md#досылка-и-квитанции
 * spec: brief/client-app.md#устройство-протокола
 * spec: brief/client-app.md#файлы-клиентского-приложения
 */
final class WebsocketMessenger implements Messenger, PollMessenger, ContactMessenger, LocationMessenger, \Mercurius\Messenger\ChatTypes, AnswerStreamMessenger, \Mercurius\Messenger\StepDetailMessenger, SessionStatusMessenger, FileUploads
{
    public const NAME = 'ws';
    /** chats of this channel start with it, so a router can tell them from others */
    public const PREFIX = 'ws:';
    public const TEXT_MAX = 65536;
    /** the longest quote of a reply, in characters: the bound of a quote of Telegram */
    public const QUOTE_MAX = 1024;
    /** the largest file sent to a client: it goes base64 in one frame */
    public const UPLOAD_MAX = 20_000_000;

    /** @var array<string, array<int, Connection>> */
    private array $connections = [];
    /** @var array<string, list<string>> frames waiting for a client of the chat */
    private array $outbox = [];
    /** @var array<string, string> files the clients sent, by id, the oldest first */
    private array $files = [];
    private int $fileBytes = 0;
    /**
     * @var array<string, array{user: string, name: string, mime: ?string, at: int, bytes: string, size: int, big: bool, used: bool}> files that
     *      came apart from a message, by id, the oldest first: waiting to be named in one, or named and kept for the agent
     */
    private array $uploads = [];
    private int $uploadBytes = 0;
    /** @var array<string, array{chat: string, sender: string}> the chat of a press and the presser's address, by its id */
    private array $presses = [];
    private int $next = 1;
    /** a random tag of this process in the ids of messages */
    private readonly string $tag;
    /** @var array<string, array{chat: string, text: string}> open streams by id: their chat and the text so far */
    private array $streams = [];
    /** @var array<string, array{ack: string, at: int}> receipts by chat, sender and client_id, the oldest first */
    private array $repeats = [];
    private readonly EventRing $ring;
    /** @var Closure(): int */
    private readonly Closure $clock;
    /** @var (Closure(string): ?list<string>)|null */
    private ?Closure $audience = null;
    /** @var (Closure(string): ChatType)|null */
    private ?Closure $kinds = null;
    /** @var (Closure(string, array<string, mixed>): void)|null */
    private ?Closure $recorder = null;

    /** how many client_ids are remembered for repeats, and for how long (seconds) */
    public const REPEATS_MAX = 10_000;
    public const REPEAT_TTL = 86_400;
    /** streams open at once; the oldest is forgotten past it */
    public const STREAMS_MAX = 100;
    /** how long a file that came apart waits for its message (seconds), and how many are kept at once */
    public const UPLOAD_TTL = 300;
    public const UPLOADS_MAX = 1000;
    /** seconds a file over UPLOAD_MAX waits to be named in a message */
    public const BIG_TTL = 21_600;
    /** how long such a file is kept once a message named it, for the agent to read (seconds) */
    public const UPLOAD_KEPT = 900;
    /** the longest voice a client records (seconds), and the longest text of what it said kept in an event */
    public const VOICE_SECONDS_MAX = 600;
    public const TRANSCRIPT_MAX = 4000;
    /** names of files a browser plays as sound */
    private const SOUNDS = ['mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav', 'flac', 'aac', 'weba'];
    /** a chat address or a client_id from a client: short and plain */
    private const CHAT_PATTERN = '/^ws:[A-Za-z0-9_-]{1,64}$/D';
    private const CLIENT_ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';
    private const PERSONAL_PATTERN = '/^ws:p\d+$/D';

    /**
     * @param (Closure(): int)|null $clock the time in seconds, for forgetting old client_ids
     */
    public function __construct(
        private readonly int $outboxMax = 200,
        /** bytes of incoming files kept for download, the oldest forgotten first */
        private readonly int $filesMax = 64_000_000,
        ?EventRing $ring = null,
        ?Closure $clock = null,
        /** bytes of all files that came apart, and of those of one client: their own store, apart from inline files */
        private readonly int $uploadsMax = 512_000_000,
        private readonly int $uploadsPerUser = 200_000_000,
    ) {
        $this->ring = $ring ?? new EventRing();
        $this->clock = $clock ?? static fn(): int => time();
        $this->tag = bin2hex(random_bytes(4));
    }

    /**
     * The id of a message, a stream or a client's message: unique across processes, since the application keeps a
     * history of chats that outlives this one.
     *
     * spec: brief/client-app.md#досылка-и-квитанции
     */
    private function newId(string $kind): string
    {
        return $kind . $this->tag . '-' . $this->next++;
    }

    /**
     * Who gets the frames of a chat nobody is attached to by its address: the personal addresses of its members, or
     * null for a chat the application does not know (nothing is delivered then).
     *
     * @param Closure(string): ?list<string> $audience
     */
    public function useAudience(Closure $audience): void
    {
        $this->audience = $audience;
    }

    /** @param Closure(string): ChatType $kinds whether a chat is private or shared */
    public function useKinds(Closure $kinds): void
    {
        $this->kinds = $kinds;
    }

    /**
     * Where a file too big for a frame is kept for the clients: told its chat, id, name and path, says whether it took
     * it; without one a file goes whole in its frame and is at most `UPLOAD_MAX`.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     *
     * @param Closure(string, string, string, string): bool $shelf
     * @param int $max the largest file the shelf takes
     */
    public function useShelf(Closure $shelf, int $max): void
    {
        $this->shelf = $shelf;
        $this->shelfMax = $max;
    }

    /** @var (Closure(string, string, string, string): bool)|null */
    private ?Closure $shelf = null;
    private int $shelfMax = 0;

    /**
     * Called once for every frame of a chat, with its `chat` and `seq`, whether anyone is connected or not, so the
     * application can keep a history. Receipts are not passed.
     *
     * @param Closure(string, array<string, mixed>): void $recorder
     */
    public function useRecorder(Closure $recorder): void
    {
        $this->recorder = $recorder;
    }

    /** The epoch of the event numbers: another one means the server restarted and the client needs a snapshot. */
    public function epoch(): string
    {
        return $this->ring->epoch();
    }

    /**
     * The frames of a chat after `$seq`; null when they are gone or the epoch changed and the client needs a snapshot.
     *
     * @return list<array<string, mixed>>|null
     */
    public function since(string $chatId, int $seq, string $epoch): ?array
    {
        return $this->ring->since($chatId, $seq, $epoch);
    }

    /** Attaches a client to its chat and hands it what waited; the key detaches it. */
    public function attach(string $chatId, Connection $connection): int
    {
        $key = $this->next++;
        $this->connections[$chatId][$key] = $connection;
        $waiting = $this->outbox[$chatId] ?? [];
        unset($this->outbox[$chatId]);
        foreach ($waiting as $frame) {
            $connection->send($frame);
        }
        return $key;
    }

    public function detach(string $chatId, int $key): void
    {
        unset($this->connections[$chatId][$key]);
        if (($this->connections[$chatId] ?? []) === []) {
            unset($this->connections[$chatId]);
        }
    }

    /**
     * A frame of a client: a message or a press of a button. `$chatId` is the sender's personal chat; a frame with
     * `chat` belongs to that app chat instead — whether the sender may write there is the caller's check.
     *
     * @throws InvalidArgumentException when the frame is not one of them
     */
    public function receive(string $chatId, string $userId, ?string $displayName, string $frame): IncomingMessage|IncomingCallback|DuplicateMessage
    {
        try {
            $data = json_decode($frame, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('a frame is JSON');
        }
        if (!\is_array($data)) {
            throw new InvalidArgumentException('a frame is an object');
        }
        // the sender's personal address: receipts and answers to presses go only there
        $sender = $chatId;
        if (\array_key_exists('chat', $data)) {
            $chat = $data['chat'];
            if (!\is_string($chat) || preg_match(self::CHAT_PATTERN, $chat) !== 1) {
                throw new InvalidArgumentException('chat: ws:<id>');
            }
            $chatId = $chat;
        }
        $type = $data['type'] ?? null;
        if ($type === 'callback') {
            $payload = $data['data'] ?? null;
            if (!\is_string($payload) || $payload === '' || \strlen($payload) > 256) {
                throw new InvalidArgumentException('callback: data');
            }
            $id = self::PREFIX . 'cb' . $this->next++;
            $this->presses[$id] = ['chat' => $chatId, 'sender' => $sender];
            if (\count($this->presses) > 1000) {
                unset($this->presses[array_key_first($this->presses)]);
            }
            return new IncomingCallback(self::NAME, $id, $chatId, $userId, $displayName, self::str($data, 'message_id'), $payload, $id);
        }
        if ($type !== 'message') {
            throw new InvalidArgumentException('type: message or callback');
        }
        $clientId = null;
        if (\array_key_exists('client_id', $data)) {
            $clientId = self::str($data, 'client_id');
            if ($clientId === null || preg_match(self::CLIENT_ID_PATTERN, $clientId) !== 1) {
                throw new InvalidArgumentException('client_id: up to 64 of A-Z a-z 0-9 _ -');
            }
        }
        // spec: brief/client-app.md#досылка-и-квитанции — the key is the chat, the member and the client's number
        $repeatKey = $clientId === null ? null : $chatId . "\0" . $userId . "\0" . $clientId;
        if ($repeatKey !== null) {
            $seen = $this->repeats[$repeatKey] ?? null;
            if ($seen !== null && ($this->clock)() - $seen['at'] <= self::REPEAT_TTL) {
                $this->sendAck($sender, $chatId, $seen['ack'], $clientId);
                return new DuplicateMessage($chatId, $seen['ack']);
            }
        }
        $text = $data['text'] ?? '';
        if (!\is_string($text) || mb_strlen($text) > self::TEXT_MAX) {
            throw new InvalidArgumentException('message: text');
        }
        $files = $data['files'] ?? [];
        if (!\is_array($files) || \count($files) > 10) {
            throw new InvalidArgumentException('message: files, at most 10');
        }
        // every file is checked before any is taken: a refused message leaves the uploads it named usable
        $checked = [];
        foreach (array_keys($files) as $index) {
            $file = $files[$index];
            if (!\is_array($file)) {
                throw new InvalidArgumentException('file: an object');
            }
            $checked[] = $this->check($file, $userId, $checked);
        }
        $attachments = array_map($this->keep(...), $checked);
        if ($text === '' && $attachments === []) {
            throw new InvalidArgumentException('message: text or files');
        }
        $replyTo = self::str($data, 'reply_to');
        // the piece of the message replied to the member selected, as Telegram's quote: of a reply only, trimmed, bounded
        $quote = $replyTo === null ? null : self::str($data, 'quote');
        $quote = $quote === null || trim($quote) === '' ? null : mb_substr(trim($quote), 0, self::QUOTE_MAX);
        $id = $this->newId('c');
        if ($repeatKey !== null) {
            $this->remember($repeatKey, $id);
        }
        $this->sendAck($sender, $chatId, $id, $clientId);
        $kind = $this->kindOf($chatId);
        return new IncomingMessage(
            self::NAME,
            $chatId,
            $userId,
            null,
            $displayName,
            $text,
            $id,
            $replyTo,
            $kind === ChatType::Private,
            new DateTimeImmutable(),
            self::PREFIX . $id . ':' . bin2hex(random_bytes(4)),
            attachments: $attachments,
            chatKind: $kind,
            quote: $quote,
        );
    }

    /**
     * The receipt goes only to the sender's own connections: another member of a shared chat never sees it.
     *
     * ref: references/hermes-agent/tui_gateway/contracts/canonical.py@e96221f:L33-L42 (AdmissionStatus) — a receipt
     * of an admitted prompt the client can ask for again; ours carries only the message id and the client's number.
     */
    private function sendAck(string $sender, string $chatId, string $id, ?string $clientId): void
    {
        $frame = ['type' => 'ack', 'id' => $id, 'chat' => $chatId];
        if ($clientId !== null) {
            $frame['clientId'] = $clientId;
        }
        $this->sendTo($sender, $this->encode($frame), false);
    }

    /** Remembers a receipt; entries older than a day and those over the limit are forgotten, the oldest first. */
    private function remember(string $key, string $ack): void
    {
        $now = ($this->clock)();
        while (($old = array_key_first($this->repeats)) !== null && $now - $this->repeats[$old]['at'] > self::REPEAT_TTL) {
            unset($this->repeats[$old]);
        }
        unset($this->repeats[$key]);
        $this->repeats[$key] = ['ack' => $ack, 'at' => $now];
        if (\count($this->repeats) > self::REPEATS_MAX) {
            unset($this->repeats[array_key_first($this->repeats)]);
        }
    }

    public function name(): string
    {
        return self::NAME;
    }

    /** the same limit as Telegram: the application builds one set of buttons for both */
    public const MAX_BUTTON_DATA_BYTES = 64;

    public function send(OutgoingMessage $message): SendResult
    {
        $tooLong = Button::overLimit($message->buttons, self::MAX_BUTTON_DATA_BYTES);
        if ($tooLong !== null) {
            return $tooLong;
        }
        $id = $this->newId('m');
        $this->deliver($message->chatId, [
            'type' => 'message',
            'id' => $id,
            'text' => $message->text,
            'parse_mode' => $message->parseMode->value,
            'buttons' => self::buttons($message->buttons),
            'reply_to' => $message->replyToMessageId,
        ]);
        return SendResult::ok($id);
    }

    public function edit(string $chatId, string $messageId, string $text, \Mercurius\Messenger\ParseMode $parseMode = \Mercurius\Messenger\ParseMode::Plain, array $buttons = []): SendResult
    {
        $tooLong = Button::overLimit($buttons, self::MAX_BUTTON_DATA_BYTES);
        if ($tooLong !== null) {
            return $tooLong;
        }
        $this->deliver($chatId, ['type' => 'edit', 'id' => $messageId, 'text' => $text, 'buttons' => self::buttons($buttons)]);
        return SendResult::ok($messageId);
    }

    public function answerCallback(string $callbackId, ?string $text = null, bool $alert = false): void
    {
        $press = $this->presses[$callbackId] ?? null;
        unset($this->presses[$callbackId]);
        if ($press !== null) {
            // spec: brief/client-app.md#досылка-и-квитанции — like a receipt, the answer is the presser's only: it is
            // not a chat event, so other members of a shared chat neither see it nor get it from since()
            $frame = ['type' => 'answer', 'callback_id' => $callbackId, 'text' => $text, 'alert' => $alert, 'chat' => $press['chat']];
            $this->sendTo($press['sender'], $this->encode($frame), false);
        }
    }

    public function delete(string $chatId, string $messageId): bool
    {
        $this->deliver($chatId, ['type' => 'delete', 'id' => $messageId]);
        return true;
    }

    public function leave(string $chatId): bool
    {
        return false;
    }

    public function sendFile(string $chatId, string $fileName, string $content, ?string $caption = null, ?string $threadId = null): SendResult
    {
        return $this->sendMedia($chatId, MediaKind::Document, $fileName, $content, $caption, $threadId);
    }

    /**
     * A file of the agent names its kind, so a client shows a voice as a voice message and a sound as a player: a voice
     * is what the caller sends as one (as a voice message of Telegram, sendVoice); a document that is a sound by its
     * name is audio.
     *
     * spec: brief/client-app.md#голос-в-клиентском-приложении
     */
    public function sendMedia(string $chatId, MediaKind $kind, string $fileName, string $content, ?string $caption = null, ?string $threadId = null): SendResult
    {
        $kind = self::kindOfFile($kind, $fileName);
        $id = $this->newId('m');
        $this->deliver($chatId, ['type' => 'file', 'id' => $id, 'kind' => $kind->value, 'name' => $fileName, 'caption' => $caption, 'content_base64' => base64_encode($content)]);
        return SendResult::ok($id);
    }

    private static function kindOfFile(MediaKind $kind, string $fileName): MediaKind
    {
        return $kind === MediaKind::Document && \in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), self::SOUNDS, true) ? MediaKind::Audio : $kind;
    }

    /**
     * A file from the disk: a small one goes in its frame, a bigger one to the shelf, and its frame names it by `file`
     * and `size` without the content — the client asks for it apart.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     */
    public function sendMediaFrom(string $chatId, MediaKind $kind, string $fileName, string $path, ?string $caption = null, ?string $threadId = null): SendResult
    {
        $size = @\filesize($path);
        if ($size === false) {
            return SendResult::failed(SendErrorKind::NotFound, 'the file to upload is not readable');
        }
        if ($size <= self::UPLOAD_MAX) {
            $content = @\file_get_contents($path);
            return $content === false
                ? SendResult::failed(SendErrorKind::NotFound, 'the file to upload is not readable')
                : $this->sendMedia($chatId, $kind, $fileName, $content, $caption, $threadId);
        }
        $id = $this->newId('m');
        if ($this->shelf === null || !($this->shelf)($chatId, $id, $fileName, $path)) {
            return SendResult::failed(SendErrorKind::TooLong, 'the file is too big to be kept for the clients');
        }
        $this->deliver($chatId, ['type' => 'file', 'id' => $id, 'kind' => self::kindOfFile($kind, $fileName)->value, 'name' => $fileName, 'caption' => $caption, 'size' => $size, 'file' => $id]);
        return SendResult::ok($id);
    }

    public function uploadLimit(): int
    {
        return $this->shelf === null ? self::UPLOAD_MAX : \max(self::UPLOAD_MAX, $this->shelfMax);
    }

    public function sendLocation(string $chatId, float $latitude, float $longitude, ?string $threadId = null): SendResult
    {
        $id = $this->newId('m');
        $this->deliver($chatId, ['type' => 'location', 'id' => $id, 'latitude' => $latitude, 'longitude' => $longitude]);
        return SendResult::ok($id);
    }

    public function download(string $fileId, int $maxBytes): ?string
    {
        // an upload is the agent's to read only once a message named it
        $upload = $this->uploads[$fileId] ?? null;
        $bytes = $this->files[$fileId] ?? ($upload !== null && $upload['used'] && !$upload['big'] ? $upload['bytes'] : null);
        return $bytes === null || \strlen($bytes) > $maxBytes ? null : $bytes;
    }

    public function sendContact(string $chatId, string $phone, string $firstName, ?string $lastName = null, ?string $threadId = null): SendResult
    {
        $id = $this->newId('m');
        $this->deliver($chatId, ['type' => 'contact', 'id' => $id, 'phone' => $phone, 'first_name' => $firstName, 'last_name' => $lastName]);
        return SendResult::ok($id);
    }

    public function sendPoll(string $chatId, string $question, array $options, bool $anonymous = true, bool $multiple = false, ?string $threadId = null): SendResult
    {
        $id = $this->newId('m');
        $this->deliver($chatId, ['type' => 'poll', 'id' => $id, 'question' => $question, 'options' => $options, 'multiple' => $multiple]);
        return SendResult::ok($id);
    }

    /**
     * The state of the agent in a conversation, as a chat event; false for a chat the application does not know.
     *
     * ref: references/hermes-agent/tui_gateway/contracts/events.py@e96221f:L135-L305 (message.start, message.delta,
     * message.complete) — the answer as start, deltas and a final event; ours keeps the stream id and takes the steps
     * of a run into the same stream. Coalescing of deltas is the device's, not done here.
     */
    public function setStatus(string $chatId, ?string $threadId, SessionStatus $status): bool
    {
        return $this->emit($chatId, ['type' => 'status', 'status' => $status->value]
            // when the turn began: the client counts the time of it
            + ($status === SessionStatus::Working ? ['since' => gmdate('c')] : []));
    }

    /**
     * ref: packages/messenger-slack/src/SlackMessenger.php (startStream, appendStream, streamStep, stopStream) — the
     * same order of calls: start with the first text, appends, steps by id, stop with the final text; a stream of an
     * unknown chat is not started and the caller falls back to messages.
     */
    public function startStream(string $chatId, ?string $threadId, string $text): ?string
    {
        if ($this->addresses($chatId) === null) {
            return null;
        }
        $oldest = array_key_first($this->streams);
        if ($oldest !== null && \count($this->streams) >= self::STREAMS_MAX) {
            // the oldest stream is closed with what it gathered, so its clients do not keep an unfinished answer
            $this->stopStream($this->streams[$oldest]['chat'], $oldest);
        }
        $id = $this->newId('st');
        $text = mb_substr($text, 0, self::TEXT_MAX);
        $this->streams[$id] = ['chat' => $chatId, 'text' => $text];
        $this->emit($chatId, ['type' => 'stream.start', 'stream' => $id, 'text' => $text]);
        return $id;
    }

    public function appendStream(string $chatId, string $streamId, string $delta): bool
    {
        if (!$this->open($chatId, $streamId)) {
            return false;
        }
        $this->streams[$streamId]['text'] = mb_substr($this->streams[$streamId]['text'] . $delta, 0, self::TEXT_MAX);
        return $this->emit($chatId, ['type' => 'stream.delta', 'stream' => $streamId, 'text' => $delta]);
    }

    public function streamStep(string $chatId, string $streamId, string $stepId, string $title, StepState $state): bool
    {
        return $this->open($chatId, $streamId)
            && $this->emit($chatId, ['type' => 'stream.step', 'stream' => $streamId, 'step' => $stepId, 'title' => $title, 'state' => $state->value]);
    }

    /** spec: brief/client-app.md#подробности-шага — what the step is goes to every reader, its content never does */
    public function streamStepInfo(string $chatId, string $streamId, string $stepId, string $title, StepState $state, \Mercurius\Messenger\StepInfo $info): bool
    {
        return $this->open($chatId, $streamId)
            && $this->emit($chatId, ['type' => 'stream.step', 'stream' => $streamId, 'step' => $stepId, 'title' => $title, 'state' => $state->value] + $info->toArray());
    }

    /**
     * The stop frame carries the final text (the text so far when none is given) and the id of the message the stream
     * became. A final text longer than a message does not fit: the stream ends with the text so far and no message,
     * and false tells the caller to send the answer as messages, as the Slack adapter does.
     */
    public function stopStream(string $chatId, string $streamId, ?string $finalText = null, ?string $feedback = null): bool
    {
        if (!$this->open($chatId, $streamId)) {
            return false;
        }
        $sofar = $this->streams[$streamId]['text'];
        unset($this->streams[$streamId]);
        if ($finalText !== null && mb_strlen($finalText) > self::TEXT_MAX) {
            // the draft is not left on the screen: the answer follows as messages
            $this->emit($chatId, ['type' => 'stream.stop', 'stream' => $streamId, 'text' => '', 'message' => null]);
            return false;
        }
        $text = $finalText ?? $sofar;
        return $this->emit($chatId, ['type' => 'stream.stop', 'stream' => $streamId, 'text' => $text, 'message' => $this->newId('m')]);
    }

    private function open(string $chatId, string $streamId): bool
    {
        return ($this->streams[$streamId]['chat'] ?? null) === $chatId;
    }

    /**
     * Delivers a frame of a chat; false when the chat is not known to the application.
     *
     * @param array<string, mixed> $frame
     */
    private function emit(string $chatId, array $frame): bool
    {
        if ($this->addresses($chatId) === null) {
            return false;
        }
        $this->deliver($chatId, $frame);
        return true;
    }

    public function typing(string $chatId): void
    {
        // not a chat event: numbering it would evict real events from the ring during a long turn
        $text = $this->encode(['type' => 'typing', 'chat' => $chatId]);
        foreach ($this->addresses($chatId) ?? [] as $address) {
            $this->sendTo($address, $text, false);
        }
    }

    /** What the kinds resolver says; without one every chat is the private chat of one client. */
    public function kindOf(string $chatId): ChatType
    {
        return $this->kinds === null ? ChatType::Private : ($this->kinds)($chatId);
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            true,
            self::TEXT_MAX,
            true,
            formatting: Formatting::Markdown,
            maxButtonDataBytes: self::MAX_BUTTON_DATA_BYTES,
            // a file goes in one frame or to the shelf; an incoming one is kept in memory up to the limit of all files
            uploadLimitBytes: $this->uploadLimit(),
            downloadLimitBytes: $this->filesMax,
        );
    }

    /**
     * A file that came apart from its message (the application takes it over HTTP), of one client: kept in its own
     * store, apart from inline files, and named once in a message of that client as `{"file_id": <id>}` within
     * `UPLOAD_TTL`; then kept `UPLOAD_KEPT` more for the agent to read. The ids are guessable, so another client naming
     * it is refused. Every client has a budget of bytes and so has the store; past either the file is refused, nothing
     * of another client is pushed out.
     *
     * spec: brief/client-app.md#файлы-клиентского-приложения
     * @throws InvalidArgumentException a file larger than a file of this channel
     * @throws \OverflowException the budget of the client or of the store is spent
     */
    public function keepUpload(string $userId, string $name, ?string $mime, string $bytes): string
    {
        $size = \strlen($bytes);
        if ($size > self::UPLOAD_MAX) {
            throw new InvalidArgumentException('file: too large');
        }
        $this->pruneUploads();
        $own = 0;
        foreach ($this->uploads as $upload) {
            $own += $upload['user'] === $userId ? \strlen($upload['bytes']) : 0;
        }
        if ($own + $size > $this->uploadsPerUser || $this->uploadBytes + $size > $this->uploadsMax || \count($this->uploads) >= self::UPLOADS_MAX) {
            throw new \OverflowException('uploads: over the budget');
        }
        $id = self::PREFIX . $this->newId('u');
        $this->uploads[$id] = ['user' => $userId, 'name' => self::fileName($name), 'mime' => $mime, 'at' => ($this->clock)(), 'bytes' => $bytes, 'size' => $size, 'big' => false, 'used' => false];
        $this->uploadBytes += $size;
        return $id;
    }

    /**
     * A file over `UPLOAD_MAX` that came apart from its message: the application keeps its bytes on the disk, here is
     * only what a message needs to name it. It waits `BIG_TTL` to be named: the other files of the message may be as big.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     */
    public function nameUpload(string $userId, string $name, ?string $mime, int $size): string
    {
        $this->pruneUploads();
        if (\count($this->uploads) >= self::UPLOADS_MAX) {
            throw new \OverflowException('uploads: over the budget');
        }
        $id = self::PREFIX . $this->newId('u');
        $this->uploads[$id] = ['user' => $userId, 'name' => self::fileName($name), 'mime' => $mime, 'at' => ($this->clock)(), 'bytes' => '', 'size' => $size, 'big' => true, 'used' => false];
        return $id;
    }

    /**
     * The bytes of an upload of this client, taken once instead of being named in a message of this channel: the
     * application sends them elsewhere (into a place of another messenger). Null — unknown, used, expired or another
     * client's.
     *
     * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении
     *
     * @return array{name: string, mime: ?string, bytes: string, big: bool}|null `big` — its bytes are with the application
     */
    public function takeUpload(string $userId, string $fileId): ?array
    {
        $this->pruneUploads();
        $upload = $this->uploads[$fileId] ?? null;
        if ($upload === null || $upload['used'] || $upload['user'] !== $userId || ($this->clock)() - $upload['at'] > self::ttl($upload)) {
            return null;
        }
        $this->uploadBytes -= \strlen($upload['bytes']);
        unset($this->uploads[$fileId]);
        return ['name' => $upload['name'], 'mime' => $upload['mime'], 'bytes' => $upload['bytes'], 'big' => $upload['big']];
    }

    /** @param array{big: bool, ...} $upload */
    private static function ttl(array $upload): int
    {
        return $upload['big'] ? self::BIG_TTL : self::UPLOAD_TTL;
    }

    /** Forgets uploads not named in time and named ones kept long enough. */
    private function pruneUploads(): void
    {
        $now = ($this->clock)();
        foreach ($this->uploads as $id => $upload) {
            if ($now - $upload['at'] > ($upload['used'] ? self::UPLOAD_KEPT : self::ttl($upload))) {
                $this->uploadBytes -= \strlen($upload['bytes']);
                unset($this->uploads[$id]);
            }
        }
    }

    /**
     * A file of a message, checked and not yet taken: an upload of this client by its id, or an inline file decoded.
     *
     * @param array<array-key, mixed> $file
     * @param list<array{upload: ?string, name: string, mime: ?string, bytes: string, size: int, voice: bool, duration: ?int}> $before the files checked before it
     * @return array{upload: ?string, name: string, mime: ?string, bytes: string, size: int, voice: bool, duration: ?int}
     */
    private function check(array $file, string $userId, array $before): array
    {
        if (\array_key_exists('file_id', $file)) {
            $id = self::str($file, 'file_id');
            $upload = $id === null ? null : ($this->uploads[$id] ?? null);
            if ($id === null || $upload === null || $upload['used'] || $upload['user'] !== $userId
                || ($this->clock)() - $upload['at'] > self::ttl($upload) || \in_array($id, array_column($before, 'upload'), true)) {
                throw new InvalidArgumentException('file_id: unknown or used');
            }
            return ['upload' => $id, 'name' => $upload['name'], 'mime' => $upload['mime'], 'bytes' => $upload['bytes'], 'size' => $upload['size']] + self::sound($file, $upload['mime']);
        }
        $given = self::str($file, 'name');
        $content = self::str($file, 'content_base64');
        if ($given === null || $content === null) {
            throw new InvalidArgumentException('file: name and content_base64');
        }
        $bytes = base64_decode($content, true);
        if ($bytes === false) {
            throw new InvalidArgumentException('file: content_base64');
        }
        $mime = self::str($file, 'mime');
        return ['upload' => null, 'name' => self::fileName($given), 'mime' => $mime, 'bytes' => $bytes, 'size' => \strlen($bytes)] + self::sound($file, $mime);
    }

    /**
     * Whether a file is the client's recorded voice, and how long a sound or a video plays: only a sound (`audio/*`) is
     * a voice, a sound or a video (`video/*`) has a length, at most VOICE_SECONDS_MAX.
     *
     * spec: brief/client-app.md#голос-в-клиентском-приложении
     * spec: brief/client-app.md#фото-и-видео-с-камеры — a video taken by the camera of the input
     *
     * @param array<array-key, mixed> $file
     * @return array{voice: bool, duration: ?int}
     */
    private static function sound(array $file, ?string $mime): array
    {
        $voice = $file['voice'] ?? false;
        $given = isset($file['duration']);
        $duration = $given && \is_int($file['duration']) && $file['duration'] >= 1 && $file['duration'] <= self::VOICE_SECONDS_MAX ? $file['duration'] : null;
        if (!\is_bool($voice) || ($given && $duration === null)) {
            throw new InvalidArgumentException(sprintf('file: voice is true or false, duration 1 to %d seconds', self::VOICE_SECONDS_MAX));
        }
        $type = strtolower($mime ?? '');
        if ($voice && !str_starts_with($type, 'audio/')) {
            throw new InvalidArgumentException('file: only a sound (audio/*) is a voice');
        }
        if ($duration !== null && !str_starts_with($type, 'audio/') && !str_starts_with($type, 'video/')) {
            throw new InvalidArgumentException('file: only a sound or a video has a duration');
        }
        return ['voice' => $voice, 'duration' => $duration];
    }

    /** @param array{upload: ?string, name: string, mime: ?string, bytes: string, size: int, voice: bool, duration: ?int} $file a file check() accepted */
    private function keep(array $file): Attachment
    {
        $id = $file['upload'];
        $upload = $id === null ? null : ($this->uploads[$id] ?? null);
        if ($id !== null && $upload !== null) {
            $this->uploads[$id] = ['used' => true, 'at' => ($this->clock)()] + $upload;
        } else {
            // the id outlives this process in the history of the application, like the ids of messages
            $id = self::PREFIX . $this->newId('f');
            $this->store($id, $file['bytes']);
        }
        $kind = $file['voice'] ? AttachmentKind::Voice : self::kindOfMime($file['mime']);
        return new Attachment($kind, $id, $file['name'], $file['mime'], $file['size'], $file['duration']);
    }

    /** Keeps the bytes of a file; past the bound of all files the oldest are forgotten. */
    private function store(string $id, string $bytes): void
    {
        $this->files[$id] = $bytes;
        $this->fileBytes += \strlen($bytes);
        // the file just kept stays, even alone over the bound
        while ($this->fileBytes > $this->filesMax && ($oldest = array_key_first($this->files)) !== null && $oldest !== $id) {
            $this->forgetFile($oldest);
        }
    }

    private function forgetFile(string $id): void
    {
        if (isset($this->files[$id])) {
            $this->fileBytes -= \strlen($this->files[$id]);
            unset($this->files[$id]);
        }
    }

    private static function fileName(string $given): string
    {
        $name = basename(str_replace('\\', '/', $given));
        return $name === '' ? 'file' : $name;
    }

    private static function kindOfMime(?string $mime): AttachmentKind
    {
        return match (true) {
            $mime !== null && str_starts_with($mime, 'image/') => AttachmentKind::Photo,
            $mime !== null && str_starts_with($mime, 'audio/') => AttachmentKind::Audio,
            $mime !== null && str_starts_with($mime, 'video/') => AttachmentKind::Video,
            default => AttachmentKind::Document,
        };
    }

    /** @param array<array-key, mixed> $data */
    private static function str(array $data, string $key): ?string
    {
        return isset($data[$key]) && \is_string($data[$key]) ? $data[$key] : null;
    }

    /**
     * A message of a member the application accepted becomes an event of its chat: the other members and the sender's
     * other devices see the question as they see the answer. The client_id stays in the sender's receipt.
     *
     * spec: brief/client-app.md#устройство-протокола
     */
    public function published(IncomingMessage $message, int $memberId): void
    {
        $files = [];
        foreach ($message->attachments as $attachment) {
            // the id lets a client of the chat ask the application for the file
            $file = ['name' => $attachment->fileName, 'mime' => $attachment->mimeType, 'size' => $attachment->size, 'file' => $attachment->fileId, 'kind' => $attachment->kind->value];
            if ($attachment->duration !== null) {
                $file['duration'] = $attachment->duration;
            }
            if ($attachment->kind === AttachmentKind::Voice) {
                // spec: brief/client-app.md#голос-в-клиентском-приложении — not recognised yet: a `transcript` event follows
                $file['transcript'] = null;
            }
            $files[] = $file;
        }
        $this->deliver($message->chatId, [
            'type' => 'message',
            'id' => $message->messageId,
            'from' => $message->userId,
            'member' => $memberId,
            'name' => $message->displayName,
            'text' => $message->text,
            'reply_to' => $message->replyToMessageId,
            ...($message->quote === null ? [] : ['quote' => $message->quote]),
            'files' => $files,
        ]);
    }

    /**
     * What a voice of a member's message said, once the application recognised it: an event of the chat `transcript`
     * (message, file, text), numbered and replayed like the message, so every device of the chat shows the text under
     * the voice. The text is the caller's, already safe to show; it is cut to TRANSCRIPT_MAX. False — an unknown chat.
     *
     * spec: brief/client-app.md#голос-в-клиентском-приложении
     * ref: references/hermes-agent/tui_gateway/contracts/events.py@e96221f:L794-L813 (VoiceTranscriptPayload,
     *      voice.transcript) — a voice capture becomes text in an event; there the server records, here the client
     *      does and the event names the message and the file the text belongs to
     */
    public function transcribed(string $chatId, string $messageId, string $fileId, string $text): bool
    {
        return $this->emit($chatId, ['type' => 'transcript', 'message' => $messageId, 'file' => $fileId, 'text' => mb_substr($text, 0, self::TRANSCRIPT_MAX)]);
    }

    /**
     * A frame of a chat: numbered, kept in the ring, passed to the recorder and sent to every address of the chat.
     *
     * @param array<string, mixed> $frame
     * @throws JsonException when the frame cannot be encoded; nothing is numbered or kept then
     */
    private function deliver(string $chatId, array $frame, bool $keep = true): void
    {
        $addresses = $this->addresses($chatId);
        if ($addresses === null) {
            return;
        }
        // Encoded with the number it is about to get before it is numbered: a frame that cannot be encoded throws
        // here and is neither stored in the ring nor recorded.
        $text = $this->encode($frame + ['chat' => $chatId, 'seq' => $this->ring->last($chatId) + 1]);
        $numbered = $this->ring->push($chatId, $frame);
        if ($this->recorder !== null) {
            // a history that fails to keep a frame must not keep it from the chat
            try {
                ($this->recorder)($chatId, $numbered);
            } catch (\Throwable) {
            }
        }
        foreach ($addresses as $address) {
            $this->sendTo($address, $text, $keep);
        }
    }

    /**
     * An event of a chat of another messenger the application shows its clients (a place of a project in Telegram or
     * Slack): numbered and kept in the ring like a frame of a chat of this channel, passed to the recorder, and sent to
     * the addresses the audience resolver gives that are connected now — it does not wait in an outbox: a client that
     * comes later asks `since()` or reads the history.
     *
     * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении
     *
     * @param array<string, mixed> $frame
     * @throws JsonException when the frame cannot be encoded; nothing is numbered or kept then
     */
    public function publish(string $chatId, array $frame): void
    {
        $this->deliver($chatId, $frame, false);
    }

    /**
     * The addresses a frame of the chat goes to; null for an app chat the application does not know.
     *
     * @return list<string>|null
     */
    private function addresses(string $chatId): ?array
    {
        if ($this->audience === null || isset($this->connections[$chatId]) || preg_match(self::PERSONAL_PATTERN, $chatId) === 1) {
            return [$chatId];
        }
        $members = ($this->audience)($chatId);
        return $members === null ? null : array_values(array_unique($members));
    }

    /** Sends to the connections attached under one address; with `$keep` the frame waits when there are none. */
    private function sendTo(string $address, string $text, bool $keep): void
    {
        $sent = false;
        foreach ($this->connections[$address] ?? [] as $key => $connection) {
            if ($connection->send($text)) {
                $sent = true;
            } else {
                $this->detach($address, $key);
            }
        }
        if ($sent || !$keep) {
            return;
        }
        $this->outbox[$address][] = $text;
        if (\count($this->outbox[$address]) > $this->outboxMax) {
            array_shift($this->outbox[$address]);
        }
    }

    /** @param array<string, mixed> $frame */
    private function encode(array $frame): string
    {
        return json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param list<list<Button>> $rows
     * @return list<list<array{text: string, data: string}>>
     */
    private static function buttons(array $rows): array
    {
        return array_map(static fn(array $row): array => array_map(static fn(Button $b): array => ['text' => $b->text, 'data' => $b->data], $row), $rows);
    }
}
