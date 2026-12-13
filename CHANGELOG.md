# Changelog

All notable changes to `ramon/chat` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/) (pre-1.0: a minor bump may break).

## [Unreleased]

### Added
- Integration with [fof/ignore-users](https://github.com/FriendsOfFlarum/ignore-users). Someone a member ignores can no longer start a direct conversation with them, invite them to a group conversation or keep writing in a one-to-one conversation they already had; the composer says the conversation no longer takes messages, without saying why. Group conversations that already exist keep working for everyone, as with private discussions in fof/byobu. Messages from users the reader ignores are collapsed, with a button to show them, and no longer play the notification sound. Ignoring stays one-way, and staff with "cannot be ignored" are unaffected.

### Fixed
- After the session ends in another tab (sign-out or expiry), messages arriving over the websocket no longer trigger requests to `/api/chat-messages` that fail with `401` and show a "permission denied" alert for each one. The poller and the websocket now share one "session ended" state: the first `401` from any background request stops both.
- The "clean up releases" workflow no longer deletes published releases or their git tags. It only prunes old release drafts, so every tagged version stays installable from Packagist.
- Muting the chat notification sound now works. The preference is stored as a string, and the client only checked for `false`, so it never matched.
- Archiving a channel now behaves like posting a discussion by hand. The core `Started` and `Posted` events fire for the transcript, so tag counters, mentions, subscriptions, notifications and search pick it up. They, and `ChannelWasArchived`, fire after the database commit, so a failing listener can no longer undo the archive.
- A channel's archive stamps (`archived_at`, `archived_by_id`, `archived_discussion_id`) now always follow its status: the model clears them whenever a channel leaves the archived state, whichever code path changes it.
- Join, leave, add and invite notices, and the bot's "started a discussion" notice, now show the member's current name. They store the account id instead of a copy of the name, so a rename or a GDPR anonymisation reaches old notices too, and a deleted account shows as `[deleted]`. A migration converts existing notices; a name that matches no account is kept as it was.
- Two tabs saving the same channel draft at once no longer create duplicate drafts. The unique index now covers channel drafts too (`coalesce(thread_id, 0)` stands in for the null `thread_id`: a virtual `thread_scope` column on MySQL, MariaDB and SQLite, an expression index on PostgreSQL, so PostgreSQL 10 and 11 keep working), and a migration keeps only the newest of any existing duplicates.
- Deleting a tag no longer leaves its chat channels pointing at a tag that does not exist. They become private and unlinked, so members keep them and an admin can link them to another tag. A migration does the same for channels whose tag is already gone.
- Database integrity: `chat_channel_rank_user` gets a primary key (needed by managed MySQL with `sql_require_primary_key`) and a foreign key that keeps its `channel_id` equal to the rank's channel. `chat_messages.webhook_id` and `chat_channels.archived_discussion_id` get foreign keys that clear the id when the webhook or discussion is deleted. Migrations fix the existing rows first, and all of them can be rolled back.
- With `debug` on, every extension page in the admin panel crashed with `No module found for core:forum/app`. The shared message and thread models now import the common app (#68, thanks @rafaucau for the report and @karl-bullock for the fix).
- A channel's member count follows one rule everywhere (active, visible memberships) and is recounted in the database instead of adjusted in memory, so two members joining at the same moment no longer cancel each other out. A migration recounts every channel, which also stops counting hidden moderators in channels touched by an earlier recount.
- Webhook delivery counts are incremented in the database, so simultaneous deliveries are no longer lost.
- Deleting or anonymising a user's chat data (GDPR) now refreshes the message, member, reply and unread counts of the channels they were in, and removes threads left without messages.
- `chat:prune` now also purges channels that were deleted longer ago than the retention window, and removes threads left without messages.
- New-discussion announcements and incoming webhook messages go through the same `MessageDispatcher` path as members' messages (`MessageDispatcher::sendAs()`). They are saved in one transaction with the channel counters, and announcements now count as unread for the channel's members, like webhook messages already did. The webhook's delivery count is recorded in the same transaction.
- Editing, deleting, purging and restoring a message write the message and the channel and thread counters in one transaction, and their realtime events fire only after the commit. A failure halfway no longer leaves a sidebar counting a message that is gone.
- The chat's own API actions (send, read, join, members, moderators, ranks, transfer, notifications, status, archive, reactions, bookmarks, thread tracking, reports) now validate their input and answer `422` with the field's message, the same way core validators do. Before, a wrong type was silently converted (`"abc"` became `0`, `"yes"` became `true`, an unknown thread notification level became "always"), and an array sent as an archive title caused a `500`.
- Pinned replies inside threads now show in the channel's pinned list. The list asks for `filter[includeThreadReplies]`, but no filter had that key, so the parameter was ignored and thread replies were always left out.
- Moving messages fires `MessageWasMoved` only after the database commit. The listeners move attachment files on disk and adjust unread counts, so a move that rolled back (for example, a send racing it for the same message number) used to leave them done anyway.
- `GET /api/chat-messages/{id}/revisions` returns the edit history again. The response handler read the wrong argument and serialized the request context instead of the revisions.
- A failed request in the chat no longer shows two error alerts (the core's and the chat's own). Requests whose errors the chat reports itself now opt out of the core alert.
- Screen readers announce new messages from other members in the open channel. The live region was there but never received any text.
- Chat reports in the flarum/flags dropdown are fetched again each time the list opens, so resolved reports disappear and new ones show up without reloading the page. The integration now extends flarum/flags by module path, so it also works when flarum/flags loads its components lazily.
- The browser snapshot that paints the chat before the server answers no longer stores messages from private channels and direct conversations. It is kept in `localStorage` for up to 7 days, unencrypted, so their history and last message now always come from the server.
- The chat no longer redeclares another theme's variables. Its stylesheet used to set `--avocado-*` and `--shadow-*` on `:root` as fallbacks, so with the Avocado theme (or any theme using `--shadow-*`) the result depended on which extension's CSS loaded last. The components now read the chat's own `--chat-*` tokens, each resolved from the theme's value when it exists (`var(--avocado-border-soft, …)`) and from core variables otherwise. Themes that style the chat through `--avocado-*`, like Avocado and Canela, keep working; a theme can also set the `--chat-*` tokens directly.
- **Security:** in a direct conversation, only participants can add or remove people, and the one-to-one rule (a conversation between two people that already has messages takes no one else) applies to every participant, including global chat moderators. Before, a moderator taking part in someone else's one-to-one could invite a third person, who would then read the whole private history, and could remove the person who started it. Moderators and admins outside the conversation can no longer change its members, and only an admin can remove the person who started a direct conversation.
- A webhook delivery whose `text` is a list or an object is refused with `422`. Before, it was posted as the literal message "Array".
- A chat mention is saved only with the id its type needs (`user` with a user, `group` with a group, `here`/`all` with neither). The database does not enforce this, so the model does.
- The daily `chat:prune` run no longer starts while the previous one is still going.

### Performance
- The channel list no longer runs queries per channel. Visibility, the reader's membership, whether they left and the unread count of channels open to everyone are now loaded once per page, so a full sidebar costs the same number of queries as a short one. In the test suite, a page of 40 mixed channels went from 98 queries to 18.
- A channel moderator reading messages no longer costs one query per author: the authors' memberships, which decide whether the moderator may delete their messages, are loaded once per page.
- Message search (`filter[q]`) uses the database's text search, like the core does for posts: a `FULLTEXT` index on MySQL and MariaDB, and a GIN index over `to_tsvector` on PostgreSQL with the forum's `pgsql_search_configuration`. SQLite, the core's CJK mode and words shorter than three letters still use `LIKE`. `LIKE` wildcards in the search term are now matched literally on every database. On large forums, the migration that adds the index can take a few minutes on MySQL and MariaDB.
- Dropped the index on `chat_message_reactions.message_id`: it repeated the start of the `(message_id, user_id, emoji)` unique index, which already serves every lookup by message and the foreign key, so it only cost time on each reaction.

### Added
- This changelog.
- JS unit tests (`npm test` in `js/`) for the forum's pure helpers: message length limits, rank colours (checked against the PHP `RankPalette` output, so the editor preview and the saved colour can't drift apart), the file URL allowlist and emoji shortcodes. They run on Node's built-in test runner, with no new dependency, and the frontend workflow runs them on every push.
- A "Chat" section on the user settings page (`/settings`). Members can turn the chat off for their account, choose between the drawer and the full page, mute the notification sound, opt out of `@here`/`@all` and stop chat mention emails. These preferences already existed but had no controls.
- `php flarum chat:recount [--channel=ID ...]` recalculates the chat's counters (messages, members, thread replies, unread) from the database. Run it after editing the database by hand or after an import.

### Changed
- README: the `composer.json` example for extensions that build on the chat now requires `^0.4`.
- `composer.json`: `flarum/flags`, `flarum/gdpr`, `flarum/audit` and `flarum/messages` are listed under `suggest`; `flarum/flags` is declared as an optional dependency so Flarum boots it first.
- The Composer dist archive no longer ships the JS toolchain and static analysis config.
- **API:** starting a direct conversation and answering a channel invitation are now endpoints of the `chat-channels` resource: `POST /api/chat-channels/direct` (was `/api/chat/direct`), `POST /api/chat-channels/{id}/invites/accept` and `/decline` (were `/api/chat/invites/{id}/accept` and `/decline`). They answer with the channel serialized by the resource itself instead of an internal second API request, so the response always has the full document; `meta.serialized` is gone. `userIds` must be a list of integers (`422` otherwise). Declining an invitation to a channel that was deleted in the meantime now answers `404`.
- **API:** moving messages, the selection transcript and drafts are now endpoints of the JSON:API resources: `POST /api/chat-messages/move` (was `/api/chat/messages/move`), `POST /api/chat-messages/transcript` (was `/api/chat/transcript`), and a new `chat-drafts` resource with `GET /api/chat-drafts` and `POST /api/chat-drafts` (were `/api/chat/drafts`). The response bodies keep their attributes. Their input is validated like the other chat actions: `messageIds` and `channelId` must be integers, `format` must be `markup` or `plain`, and `content` must be text (`422` otherwise).
- For extension developers: `chat_messages.system_data` stores `userId`/`actorId` instead of `username`/`actor`. The API and realtime payloads still carry `username`/`actor`, resolved when the message is shown (`Ramon\Chat\Service\SystemDataPresenter`).
- Code scanning cleanup after the Psalm 7 upgrade: the upload `ETag` check uses a constant-time comparison, the webhook rate-limit key hashes the IP with SHA-256 instead of SHA-1, and methods that override a parent or interface method carry `#[\Override]`. The Psalm taint report now uploads only real findings, and CodeQL skips the E2E harness and the CI release scripts.
- The security workflow drops findings suppressed with `nosemgrep` from the Semgrep SARIF before uploading it. Code scanning ignores the suppression mark, so a reviewed false positive stayed open as an alert.
- CI cleanup. Release tags now point at a commit that carries the `js/dist` built by the release job, so the Composer archive and the build provenance attestation cover the same files. The branch sync no longer pushes into branches of pull requests opened by other people, and Dependabot auto-merge checks the pull request's author instead of whoever triggered the event. The workflows run on Node 24, PHPStan runs once (in the backend workflow), the typings and translation checks share one `composer update`, CodeQL failures fail the job, the Semgrep image is pinned by digest, and every workflow starts from `permissions: {}`.
- The forum's realtime client types every event payload it receives (`RealtimeEvents` maps each `ramonChat.*` event to its payload), and the Pusher channel and connection it reads from flarum/realtime have their own types instead of `any`. A handler bound to an event with the wrong payload type no longer compiles.
- The E2E suites require `CHAT_E2E_BASE` and refuse to start without it, instead of defaulting to a live forum.
- For extension developers: `ChannelResource` now only translates HTTP (input validation, policy abilities, response). The rules and events of each action moved to services you can call or decorate: `ChannelMembers` (join, leave, remove, invite and invitation answers), `ModeratorManager`, `ChannelLifecycle` (create, edit, status, delete), `ChannelSettings` (tag and audience flags), `ChannelRanks::assertWithinRate()`, `OwnershipTransfers::stateFor()` and `DirectChannels::labelFor()`. Routes, payloads and responses are unchanged. The rate-limit constants on `ChannelResource` remain as deprecated aliases of the new ones on the services.
- For extension developers: the forum's `ChatState` delegates composer state (drafts, reply/edit targets, pending uploads) to `ChatState#composer` (`ComposerState`) and typing indicators to `ChatState#typingState` (`TypingState`). Every existing `ChatState` method keeps its signature, and `drafts` and `typing` are still readable.
- The channel form and channel info dialogs are split into smaller parts. Close, reopen, archive, unarchive and delete share one implementation (`utils/channelLifecycle`) instead of a copy in each dialog; the channel image and the message length are their own fields (`ChannelImageField`, `MessageLengthField`); and the members tab is its own component (`ChannelMembersTab`) with its data and actions in `ChannelMembersState`, which the dialog keeps across tab switches. Deleting a channel from the info dialog now shows the server's error message when there is one.

## [0.4.1] - 2026-11-02

### Added
- Start direct messages from the sidebar, and let admins choose who answers the profile "Send message" button when `flarum/messages` is also installed.

## [0.4.0] - 2026-10-29

### Fixed
- Parallel joins and direct message starts no longer create duplicate memberships or conversations.
- Concurrent messages are counted without losing increments.
- Moving messages while someone is sending answers with a retry message instead of a server error.
- Thread follow state is kept per reader.
- A member's own messages and edits reach their other open tabs.
- The rank membership index name fits MySQL when a table prefix is used.

### Security
- A webhook key is shown only in the response that created it.
- Attachments stay off the public disk while the forum is closed to guests.
- Channel ranks can no longer imitate forum staff badges.
- The bot avatar URL goes through the chat protocol allowlist.

## [0.3.4] - 2026-10-25

### Added
- Channels for everyone: auto-join channels include every member without a database row per user.

### Fixed
- Mention notifications respect individual channel access and skip people outside a direct conversation.
- `@all` and `@here` are counted without listing every member.
- Hidden members are left out of the member count.

## [0.3.3] - 2026-10-18

### Added
- Reporting chat messages to moderators (with `flarum/flags`).

### Fixed
- No duplicate "Send a message" entry when `flarum/messages` is enabled.

## [0.3.2] - 2026-10-07

### Added
- Webhooks can post as a chosen author.

## [0.3.1] - 2026-10-06

### Changed
- Message sending uses the message model's connection for its transaction.

## [0.3.0] - 2026-10-06

### Added
- Channel ownership: promotion notices, owner to owner transfer and succession.
- Public attachments can be stored on `fof/upload`'s storage.
- Every shared state change (archive, close, delete, unarchive) reaches members live.
- The chat moves between header button, drawer and full screen page.

### Changed
- The forum loads the chat UI lazily (initial bundle 56.7 KB to 21.0 KB gzip).

### Security
- Upload privacy follows parent tags; includes are scoped; group mentions are gated; the realtime audience is filtered.
- Channel creation, membership, announcements and archiving are hardened.

Versions before 0.3.0 are listed on the [releases page](https://github.com/ram0ng1/chat/releases) and in the git tags.

[Unreleased]: https://github.com/ram0ng1/chat/compare/v0.4.1...HEAD
[0.4.1]: https://github.com/ram0ng1/chat/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/ram0ng1/chat/compare/v0.3.4...v0.4.0
[0.3.4]: https://github.com/ram0ng1/chat/compare/v0.3.3...v0.3.4
[0.3.3]: https://github.com/ram0ng1/chat/compare/v0.3.2...v0.3.3
[0.3.2]: https://github.com/ram0ng1/chat/compare/v0.3.1...v0.3.2
[0.3.1]: https://github.com/ram0ng1/chat/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/ram0ng1/chat/compare/v0.2.4...v0.3.0
