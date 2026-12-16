# mercurius-messenger

**English** | [Русский](README.ru.md) | [中文](README.cn.md)

A unified messenger interface: a normalized message model, messenger capabilities, optional features (topics, polls, reactions, streaming, ephemeral messages, session status), routing between messengers, a chat dispatcher and a WebSocket messenger. Messengers plug in as adapters in their own packages: [mercurius-messenger-telegram](https://github.com/opencck/mercurius-messenger-telegram) for Telegram; Slack and others follow.

Part of [Mercurius](https://github.com/opencck/mercurius) — an autonomous personal agent. The package does not depend on the Mercurius application and can be used on its own.

**Status:** early development.

**Stack:** PHP 8.2+, AMPHP v3.

## Installation

The package is not on Packagist yet; install it from GitHub:

```bash
composer config repositories.mercurius-messenger vcs https://github.com/opencck/mercurius-messenger
composer require opencck/mercurius-messenger:dev-master
```

Requires the `json` and `mbstring` extensions.

## Usage

### Adapters

A messenger is a package of its own that implements `Messenger` (and the optional interfaces it supports) and turns its updates into `IncomingMessage`. Each adapter runs `Testing\MessengerContract`, the common contract test of a messenger, against a fake server of its messenger.

### Streaming a reply

```php
$first = $messenger->send(new OutgoingMessage($chatId, 'Thinking…'));
foreach ($deltas as $textSoFar) {
    $messenger->edit($chatId, $first->messageId, $textSoFar); // edits within 1 s are coalesced
}
```

### WebSocket messenger

`Websocket\WebsocketMessenger` is a second messenger: JSON frames over WebSocket, one private chat per client
(`ws:<name>`). The package does not depend on a WebSocket library: the application authenticates the client, wraps
its connection in `Websocket\Connection`, attaches it to the chat and passes received frames to `receive()`.
What is sent while no client of the chat is connected waits in a bounded outbox.

```php
$ws = new WebsocketMessenger();
$messenger = new RoutingMessenger($telegram, [WebsocketMessenger::PREFIX => $ws]); // ws:… chats go to the socket

$key = $ws->attach('ws:p1', $connection);
$incoming = $ws->receive('ws:p1', 'p1', 'Owner', $frame); // IncomingMessage or IncomingCallback
$ws->detach('ws:p1', $key);
```

Frames from the client: `{"type":"message","text":"…","reply_to":"m3","files":[{"name":"a.txt","mime":"text/plain","content_base64":"…"}]}`
and `{"type":"callback","data":"…","message_id":"m3"}`. To the client: `message` (id, text, parse_mode, buttons,
reply_to), `edit`, `delete`, `answer`, `file`, `location`, `contact`, `poll`, `typing` and `ack` with the id of the
client's message. A sound may come as the client's recorded voice — `"voice":true` and `"duration"` in
seconds — and becomes a voice attachment; `transcribed()` sends `transcript` (message, file, text) once the
application recognised it.

## Main interfaces

| Type | Purpose |
|------|---------|
| `Messenger` | `name()`, `send(OutgoingMessage): SendResult`, `edit(chatId, messageId, text, ParseMode = Plain, buttons = []): SendResult` (the message gets exactly these buttons), `answerCallback(callbackId, text, alert)`, `sendFile(chatId, fileName, content, caption, threadId): SendResult`, `sendMedia(chatId, MediaKind, fileName, content, caption, threadId)` (document, photo, audio, video, voice, animation), `download(fileId, maxBytes): ?string` (an incoming file; null when larger or not downloaded), `delete(chatId, messageId)`, `leave(chatId)`; `typing(chatId)`, `capabilities(): Capabilities` |
| `ForumMessenger` (optional) | forum topics: `createTopic(chatId, name): ?string` (thread id), `editTopic`, `closeTopic`, `reopenTopic`, `deleteTopic` — best effort, false or null on failure |
| `RightsMessenger` (optional) | `rights(chatId): ?BotRights` — the bot's status in a group, whether it sees every message (privacy mode off or an administrator), whether it may manage and delete topics; null on failure |
| `PollMessenger`, `ContactMessenger`, `LocationMessenger` (optional) | `sendPoll(chatId, question, options, anonymous, multiple, threadId)`, `sendContact(chatId, phone, firstName, lastName, threadId)`, `sendLocation(chatId, latitude, longitude, threadId)`; check with `instanceof`. `RoutingMessenger` offers all of them and gives the chat of a messenger without one a failure |
| `Capabilities`, `Formatting` | what a messenger can do: edit, message length, buttons and their limits, delete, markup dialect (`telegram-html`, `slack-mrkdwn`, `markdown`, `plain`), send interval, typing with text, threads, topics, file limits; every field past the first three has a default |
| `AnswerStreamMessenger`, `ReactionMessenger`, `EphemeralMessenger`, `SessionStatusMessenger` (optional) | native stream of an answer (`startStream`, `appendStream`, `streamStep` for the steps of a run — with what a step is through the optional `StepDetailMessenger`, `stopStream` with feedback buttons), a reaction on a message, a message one person sees, the state of the agent in a conversation (`SessionStatus`); `RoutingMessenger` offers them all |
| `ChatType`, `RepliedMessage`, `ChatMove` | normalized parts of `IncomingMessage`: private chat, group or channel; the replied message (author, text); a chat that got a new id |
| `RoutingMessenger` | one `Messenger` over several: a chat whose id starts with a prefix (`ws:`) goes to its messenger, the rest to the default one; `capabilitiesOf(chatId)` gives the capabilities of the messenger of that chat |
| `Testing\MessengerContract` | abstract PHPUnit test every messenger passes; extend it with `messenger()` and `chatId()` |
| `IncomingMessage` | immutable normalized message: messenger, chatId, userId, userName, displayName, text, messageId, replyToMessageId, isPrivateChat, receivedAt, updateId (`dedupeKey()`), threadId, isEdited, raw, attachments (`Attachment`), repliedAttachments (files of the message it replies to), chatKind, chatTitle, isForum, threadIsConversation, topicName, topicOpened, forwarded, quote, replied, moved, contentSummary (what a message without text was) |
| `Attachment`, `AttachmentKind` | a file that came with a message: kind (`voice`, `audio`, `video_note`, `photo`, `video`, `animation`, `document`), fileId for `Messenger::download`, fileName, mimeType, size, duration, width, height, forwarded; a photo is its largest size, stickers are skipped |
| `OutgoingMessage` | chatId, text, replyToMessageId, `ParseMode` (`plain`, `markdown`, `html`, `markdown_v2`), threadId, disableLinkPreview, buttons (rows of `Button`) |
| `Button` | inline button: text and up to 2000 bytes of callback data; the limit of a messenger is `Capabilities::$maxButtonDataBytes` (Telegram: 64), over it `send` and `edit` return a failed `SendResult` without calling the messenger |
| `IncomingCallback`, `CallbackHandler` | a button press and its handler; presses bypass the chat queue (`ChatDispatcher::dispatchCallback`) |
| `IncomingPost`, `PostHandler` | a post of a channel where the bot is an admin, or its edit (`channel_post`, `edited_channel_post`); bypasses the chat queue (`ChatDispatcher::dispatchPost`) |
| `IncomingMembership`, `MembershipHandler` | the bot was added to a chat or removed from it (`my_chat_member`), with who did it and its admin rights (`rights`: `can_post_messages`…); also bypasses the chat queue (`ChatDispatcher::dispatchMembership`). Long polling asks for it by default; pass `my_chat_member` to `setWebhook` too |
| `SendResult` | `ok()` / `failed()`: success, messageId, continuationMessageIds (split text), `SendErrorKind` (`too_long`, `bad_format`, `forbidden`, `not_found`, `rate_limited`, `transient`, `unknown`), retryAfter, error |
| `MessageHandler` | `handle(IncomingMessage): void` — implemented by the application |
| `ChatDispatcher` | runs the handler: chats concurrently, one chat in order; bounded queue per chat; with `splitDelay` (seconds) a text the client split at the limit is glued back: a part of `splitThreshold` (4000) characters or more waits for the next one from the same person, chat and topic |
| `Deduplicator` | bounded LRU of recent update ids; with `firstSeen` (a closure over a store, e.g. a database table) an update redelivered after a restart is dropped too, and a failing store lets updates through |
| `TextSplitter` | splits text by paragraphs and lines, keeps ``` code blocks; UTF-16 length |

## Checks

```bash
composer install
composer check             # unit tests, PHPStan (max), Psalm (level 1)
```

## License

[MIT](LICENSE)
