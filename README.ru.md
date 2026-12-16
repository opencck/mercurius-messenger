# mercurius-messenger

[English](README.md) | **Русский** | [中文](README.cn.md)

Единый интерфейс мессенджера: нормализованная модель сообщения, возможности мессенджера, необязательные возможности (темы, опросы, реакции, стрим ответа, сообщения для одного человека, статус сессии), маршрутизация между мессенджерами, диспетчер чатов и мессенджер WebSocket. Мессенджеры подключаются адаптерами в своих компонентах: [mercurius-messenger-telegram](https://github.com/opencck/mercurius-messenger-telegram) — Telegram; Slack и другие — следом.

Часть проекта [Меркуриус (Меркурий, Mercurius)](https://github.com/opencck/mercurius) — автономного персонального агента. Компонент не зависит от приложения Меркуриуса и может использоваться отдельно.

**Статус:** ранняя разработка.

**Стек:** PHP 8.2+, AMPHP v3.

## Установка

Пакета пока нет на Packagist, он ставится из GitHub:

```bash
composer config repositories.mercurius-messenger vcs https://github.com/opencck/mercurius-messenger
composer require opencck/mercurius-messenger:dev-master
```

Нужны расширения `json` и `mbstring`.

## Использование

### Адаптеры

Мессенджер — отдельный компонент: он реализует `Messenger` (и те необязательные интерфейсы, которые поддерживает) и переводит свои обновления в `IncomingMessage`. Каждый адаптер прогоняет `Testing\MessengerContract` — общий тест договора мессенджера — на поддельном сервере своего мессенджера.

### Ответ по мере генерации

```php
$first = $messenger->send(new OutgoingMessage($chatId, 'Думаю…'));
foreach ($deltas as $textSoFar) {
    $messenger->edit($chatId, $first->messageId, $textSoFar); // правки чаще раза в секунду склеиваются
}
```

### Мессенджер WebSocket

`Websocket\WebsocketMessenger` — второй мессенджер: JSON-кадры по WebSocket, у каждого клиента свой личный чат
(`ws:<имя>`). Компонент не зависит от библиотеки WebSocket: приложение проверяет клиента, оборачивает соединение в
`Websocket\Connection`, привязывает его к чату и передаёт полученные кадры в `receive()`. Отправленное, пока клиента
чата нет, ждёт в ограниченной очереди.

```php
$ws = new WebsocketMessenger();
$messenger = new RoutingMessenger($telegram, [WebsocketMessenger::PREFIX => $ws]); // чаты ws:… уходят в сокет

$key = $ws->attach('ws:p1', $connection);
$incoming = $ws->receive('ws:p1', 'p1', 'Owner', $frame); // IncomingMessage или IncomingCallback
$ws->detach('ws:p1', $key);
```

Кадры клиента: `{"type":"message","text":"…","reply_to":"m3","files":[{"name":"a.txt","mime":"text/plain","content_base64":"…"}]}`
и `{"type":"callback","data":"…","message_id":"m3"}`. Клиенту: `message` (id, text, parse_mode, buttons, reply_to),
`edit`, `delete`, `answer`, `file`, `location`, `contact`, `poll`, `typing` и `ack` с номером сообщения клиента. Звук может
прийти как записанный клиентом голос — `"voice":true` и `"duration"` в секундах — и становится голосовым вложением;
`transcribed()` шлёт `transcript` (message, file, text), когда приложение его распознало.

## Основные интерфейсы

| Тип | Назначение |
|-----|------------|
| `Messenger` | `name()`, `send(OutgoingMessage): SendResult`, `edit(chatId, messageId, text, ParseMode = Plain, buttons = []): SendResult` (у сообщения остаются ровно эти кнопки), `answerCallback(callbackId, text, alert)`, `sendFile(chatId, fileName, content, caption, threadId): SendResult`, `sendMedia(chatId, MediaKind, fileName, content, caption, threadId)` (документ, фото, аудио, видео, голосовое, анимация), `download(fileId, maxBytes): ?string` (входящий файл; null — больше предела или не скачался), `delete(chatId, messageId)`, `leave(chatId)`; `typing(chatId)`, `capabilities(): Capabilities` |
| `ForumMessenger` (необязательный) | темы форума: `createTopic(chatId, name): ?string` (номер темы), `editTopic`, `closeTopic`, `reopenTopic`, `deleteTopic` — без исключений, при неудаче false или null |
| `RightsMessenger` (необязательный) | `rights(chatId): ?BotRights` — статус бота в группе, видит ли он все сообщения (режим приватности выключен или он администратор), может ли управлять темами и удалять их; при неудаче null |
| `PollMessenger`, `ContactMessenger`, `LocationMessenger` (необязательные) | `sendPoll(chatId, question, options, anonymous, multiple, threadId)`, `sendContact(chatId, phone, firstName, lastName, threadId)`, `sendLocation(chatId, latitude, longitude, threadId)`; проверка — `instanceof`. `RoutingMessenger` предлагает все и отвечает неудачей для чата мессенджера, у которого такого нет |
| `Capabilities`, `Formatting` | что умеет мессенджер: правка, длина сообщения, кнопки и их пределы, удаление, диалект разметки (`telegram-html`, `slack-mrkdwn`, `markdown`, `plain`), интервал отправки, текст в «печатает», треды, темы, пределы файлов; всё, кроме первых трёх полей, — с умолчаниями |
| `AnswerStreamMessenger`, `ReactionMessenger`, `EphemeralMessenger`, `SessionStatusMessenger` (необязательные) | нативный стрим ответа (`startStream`, `appendStream`, `streamStep` — шаги запуска, с тем, что за шаг, — через необязательный `StepDetailMessenger`, `stopStream` с кнопками отзыва), реакция на сообщение, сообщение, которое видит один человек, состояние агента в беседе (`SessionStatus`); `RoutingMessenger` предлагает их все |
| `ChatType`, `RepliedMessage`, `ChatMove` | нормализованные части `IncomingMessage`: личный чат, группа или канал; сообщение, на которое ответ (автор, текст); чат, получивший новый id |
| `RoutingMessenger` | один `Messenger` поверх нескольких: чат, id которого начинается с приставки (`ws:`), уходит своему мессенджеру, остальное — мессенджеру по умолчанию; `capabilitiesOf(chatId)` — возможности мессенджера этого чата |
| `Testing\MessengerContract` | абстрактный тест PHPUnit, который проходит каждый мессенджер; наследник задаёт `messenger()` и `chatId()` |
| `IncomingMessage` | неизменяемое нормализованное сообщение: messenger, chatId, userId, userName, displayName, text, messageId, replyToMessageId, isPrivateChat, receivedAt, updateId (`dedupeKey()`), threadId, isEdited, raw, attachments (`Attachment`), repliedAttachments (файлы сообщения, на которое это ответ), chatKind, chatTitle, isForum, threadIsConversation, topicName, topicOpened, forwarded, quote, replied, moved, contentSummary (чем было сообщение без текста) |
| `Attachment`, `AttachmentKind` | файл, пришедший с сообщением: вид (`voice`, `audio`, `video_note`, `photo`, `video`, `animation`, `document`), fileId для `Messenger::download`, fileName, mimeType, size, duration, width, height, forwarded; фото — самый большой размер, стикеры пропускаются |
| `OutgoingMessage` | chatId, text, replyToMessageId, `ParseMode` (`plain`, `markdown`, `html`, `markdown_v2`), threadId, disableLinkPreview, buttons (ряды `Button`) |
| `Button` | кнопка под сообщением: текст и до 2000 байт данных нажатия; предел мессенджера — `Capabilities::$maxButtonDataBytes` (Telegram — 64), сверх него `send` и `edit` возвращают неудачный `SendResult`, не обращаясь к мессенджеру |
| `IncomingCallback`, `CallbackHandler` | нажатие кнопки и его обработчик; нажатия идут в обход очереди чата (`ChatDispatcher::dispatchCallback`) |
| `IncomingPost`, `PostHandler` | пост паблика (канала Telegram), где бот — администратор, или его правка (`channel_post`, `edited_channel_post`); в обход очереди чата (`ChatDispatcher::dispatchPost`) |
| `IncomingMembership`, `MembershipHandler` | бота добавили в чат или убрали из него (`my_chat_member`), кто это сделал и права администратора (`rights`: `can_post_messages`…); тоже в обход очереди чата (`ChatDispatcher::dispatchMembership`). Long polling запрашивает это по умолчанию; в `setWebhook` передайте `my_chat_member` сами |
| `SendResult` | `ok()` / `failed()`: success, messageId, continuationMessageIds (текст разбит), `SendErrorKind` (`too_long`, `bad_format`, `forbidden`, `not_found`, `rate_limited`, `transient`, `unknown`), retryAfter, error |
| `MessageHandler` | `handle(IncomingMessage): void` — реализует приложение |
| `ChatDispatcher` | вызывает обработчик: чаты параллельно, один чат по порядку; очередь чата ограничена; с `splitDelay` (секунды) текст, который клиент разрезал на пределе, склеивается: часть от `splitThreshold` (4000) символов ждёт следующую от того же человека в том же чате и теме |
| `Deduplicator` | ограниченный LRU последних id обновлений; с `firstSeen` (замыкание над хранилищем, например таблицей базы) повторная доставка после перезапуска тоже отбрасывается, а сбой хранилища пропускает обновление |
| `TextSplitter` | режет текст по абзацам и строкам, сохраняет блоки кода ```; длина в UTF-16 |

## Проверки

```bash
composer install
composer check             # юнит-тесты, PHPStan (max), Psalm (уровень 1)
```

## Лицензия

[MIT](LICENSE)
