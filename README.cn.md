# mercurius-messenger

[English](README.md) | [Русский](README.ru.md) | **中文**

> 本文由模型翻译，尚未经人工审校；如有出入，以英文版为准。

统一的消息平台接口：规范化消息模型、消息平台能力、可选功能（话题、投票、表情回应、流式回复、仅一人可见的消息、会话状态）、消息平台间路由、聊天调度器和 WebSocket 消息平台。各消息平台以适配器形式放在各自的包中：Telegram 为 [mercurius-messenger-telegram](https://github.com/opencck/mercurius-messenger-telegram)；Slack 等随后加入。

[Mercurius](https://github.com/opencck/mercurius) 的一部分——一个自主的个人智能体。该包不依赖 Mercurius 应用，可以单独使用。

**状态：** 早期开发。

**技术栈：** PHP 8.2+、AMPHP v3。

## 安装

该包尚未发布到 Packagist；请从 GitHub 安装：

```bash
composer config repositories.mercurius-messenger vcs https://github.com/opencck/mercurius-messenger
composer require opencck/mercurius-messenger:dev-master
```

需要 `json` 和 `mbstring` 扩展。

## 用法

### 适配器

每个消息平台是一个独立的包：它实现 `Messenger`（以及它支持的可选接口），并把自己的更新转换为 `IncomingMessage`。每个适配器都在其平台的模拟服务器上运行 `Testing\MessengerContract`——消息平台的通用契约测试。

### 流式回复

```php
$first = $messenger->send(new OutgoingMessage($chatId, 'Thinking…'));
foreach ($deltas as $textSoFar) {
    $messenger->edit($chatId, $first->messageId, $textSoFar); // edits within 1 s are coalesced
}
```

### WebSocket 消息平台

`Websocket\WebsocketMessenger` 是第二个消息平台：基于 WebSocket 的 JSON 帧，每个客户端一个私聊（`ws:<name>`）。该包不依赖任何 WebSocket 库：应用负责验证客户端身份，把它的连接包装成 `Websocket\Connection`，将其挂接到该聊天，并把收到的帧交给 `receive()`。该聊天没有任何客户端连接期间发送的内容，会在有界的发件箱中等待。

```php
$ws = new WebsocketMessenger();
$messenger = new RoutingMessenger($telegram, [WebsocketMessenger::PREFIX => $ws]); // ws:… chats go to the socket

$key = $ws->attach('ws:p1', $connection);
$incoming = $ws->receive('ws:p1', 'p1', 'Owner', $frame); // IncomingMessage or IncomingCallback
$ws->detach('ws:p1', $key);
```

来自客户端的帧：`{"type":"message","text":"…","reply_to":"m3","files":[{"name":"a.txt","mime":"text/plain","content_base64":"…"}]}`
和 `{"type":"callback","data":"…","message_id":"m3"}`。发往客户端的帧：`message`（id、text、parse_mode、buttons、reply_to）、`edit`、`delete`、`answer`、`file`、`location`、`contact`、`poll`、`typing`，以及带有客户端消息 id 的 `ack`。声音可以作为客户端录制的语音发来——`"voice":true` 和以秒计的 `"duration"`——并成为语音附件；应用识别出内容后，`transcribed()` 发送 `transcript`（message、file、text）。

## 主要接口

| 类型 | 用途 |
|------|---------|
| `Messenger` | `name()`、`send(OutgoingMessage): SendResult`、`edit(chatId, messageId, text, ParseMode = Plain, buttons = []): SendResult`（消息恰好得到这些按钮）、`answerCallback(callbackId, text, alert)`、`sendFile(chatId, fileName, content, caption, threadId): SendResult`、`sendMedia(chatId, MediaKind, fileName, content, caption, threadId)`（document、photo、audio、video、voice、animation）、`download(fileId, maxBytes): ?string`（收到的文件；过大或未下载时为 null）、`delete(chatId, messageId)`、`leave(chatId)`；`typing(chatId)`、`capabilities(): Capabilities`（`canEdit`、`maxMessageLength`、`supportsButtons`） |
| `ForumMessenger`（可选） | 论坛话题：`createTopic(chatId, name): ?string`（线程 id）、`editTopic`、`closeTopic`、`reopenTopic`、`deleteTopic`——尽力而为，失败时返回 false 或 null |
| `RightsMessenger`（可选） | `rights(chatId): ?BotRights`——机器人在群组中的状态、是否能看到所有消息（隐私模式关闭或为管理员）、能否管理和删除话题；失败时返回 null |
| `PollMessenger`、`ContactMessenger`、`LocationMessenger`（可选） | `sendPoll(chatId, question, options, anonymous, multiple, threadId)`、`sendContact(chatId, phone, firstName, lastName, threadId)`、`sendLocation(chatId, latitude, longitude, threadId)`；用 `instanceof` 检查。`RoutingMessenger` 提供所有这些接口，并对没有它们的消息平台的聊天返回失败 |
| `Capabilities`、`Formatting` | 消息平台能做什么：编辑、消息长度、按钮及其上限、删除、标记方言（`telegram-html`、`slack-mrkdwn`、`markdown`、`plain`）、发送间隔、带文本的“正在输入”、线程、话题、文件上限；除前三个字段外均有默认值 |
| `AnswerStreamMessenger`、`ReactionMessenger`、`EphemeralMessenger`、`SessionStatusMessenger`（可选） | 原生流式回复（`startStream`、`appendStream`、运行步骤 `streamStep`（通过可选的 `StepDetailMessenger` 说明步骤内容）、带反馈按钮的 `stopStream`）、对消息的表情回应、仅一人可见的消息、智能体在会话中的状态（`SessionStatus`）；`RoutingMessenger` 全部提供 |
| `ChatType`、`RepliedMessage`、`ChatMove` | `IncomingMessage` 的规范化部分：私聊、群组或频道；被回复的消息（作者、文本）；获得新 id 的聊天 |
| `RoutingMessenger` | 多个消息平台之上的一个 `Messenger`：id 以前缀（`ws:`）开头的聊天交给对应消息平台，其余交给默认消息平台；`capabilitiesOf(chatId)` 给出该聊天所属消息平台的能力 |
| `Testing\MessengerContract` | 每个消息平台都要通过的抽象 PHPUnit 测试；子类实现 `messenger()` 和 `chatId()` |
| `IncomingMessage` | 不可变的规范化消息：messenger、chatId、userId、userName、displayName、text、messageId、replyToMessageId、isPrivateChat、receivedAt、updateId（`dedupeKey()`）、threadId、isEdited、raw、attachments（`Attachment`）、repliedAttachments（所回复消息的文件）、chatKind、chatTitle、isForum、threadIsConversation、topicName、topicOpened、forwarded、quote、replied、moved、contentSummary（无文本消息原本是什么） |
| `Attachment`、`AttachmentKind` | 随消息而来的文件：kind（`voice`、`audio`、`video_note`、`photo`、`video`、`animation`、`document`）、供 `Messenger::download` 使用的 fileId、fileName、mimeType、size、duration、width、height、forwarded；照片取其最大尺寸，贴纸被跳过 |
| `OutgoingMessage` | chatId、text、replyToMessageId、`ParseMode`（`plain`、`markdown`、`html`、`markdown_v2`）、threadId、disableLinkPreview、buttons（`Button` 的行） |
| `Button` | 内联按钮：文本和最多 2000 字节的回调数据；消息平台的上限为 `Capabilities::$maxButtonDataBytes`（Telegram：64），超过时 `send` 和 `edit` 不调用平台，直接返回失败的 `SendResult` |
| `IncomingCallback`、`CallbackHandler` | 一次按钮点击及其处理器；点击绕过聊天队列（`ChatDispatcher::dispatchCallback`） |
| `IncomingPost`、`PostHandler` | 机器人为管理员的频道中的一条帖子或其编辑（`channel_post`、`edited_channel_post`）；绕过聊天队列（`ChatDispatcher::dispatchPost`） |
| `IncomingMembership`、`MembershipHandler` | 机器人被加入某个聊天或被移出（`my_chat_member`），含操作者及其管理员权限（`rights`：`can_post_messages`…）；同样绕过聊天队列（`ChatDispatcher::dispatchMembership`）。长轮询默认会请求它；也要把 `my_chat_member` 传给 `setWebhook` |
| `SendResult` | `ok()` / `failed()`：success、messageId、continuationMessageIds（被拆分的文本）、`SendErrorKind`（`too_long`、`bad_format`、`forbidden`、`not_found`、`rate_limited`、`transient`、`unknown`）、retryAfter、error |
| `MessageHandler` | `handle(IncomingMessage): void`——由应用实现 |
| `ChatDispatcher` | 运行处理器：不同聊天并发，同一聊天按顺序；每个聊天有有界队列；使用 `splitDelay`（秒）时，客户端在限制处拆开的文本会被重新拼接：长度达到 `splitThreshold`（4000）个字符或更多的一部分，会等待同一个人、聊天和话题的下一部分 |
| `Deduplicator` | 最近 update id 的有界 LRU；使用 `firstSeen`（基于存储的闭包，例如数据库表）时，重启后重新投递的 update 也会被丢弃，而存储出错时 update 会被放行 |
| `TextSplitter` | 按段落和行拆分文本，保留 ``` 代码块；按 UTF-16 长度计算 |

## 检查

```bash
composer install
composer check             # unit tests, PHPStan (max), Psalm (level 1)
```

## 许可证

[MIT](LICENSE)
