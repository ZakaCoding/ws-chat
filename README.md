# Support Chat Backend

Minimal Laravel backend for durable guest-to-operator conversations. SQLite is the source of truth; Laravel Reverb only delivers committed messages in real time.

## Local setup

Requirements: PHP 8.3+, Composer, the PHP SQLite extension, and a supported Laravel Octane server.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan octane:install --server=frankenphp
```

The example environment uses SQLite at `database/database.sqlite`, Octane with FrankenPHP, Reverb on port 8080, and placeholder Reverb credentials. Replace `REVERB_APP_ID`, `REVERB_APP_KEY`, and `REVERB_APP_SECRET` outside local development. Set `REVERB_ALLOWED_ORIGINS` to the frontend origins allowed to connect.

Start each long-running process in its own terminal:

```bash
php artisan octane:start --server=frankenphp
php artisan reverb:start
php artisan queue:work --tries=3
```

The queue worker is required because `MessageCreated` uses Laravel's queued broadcasting path. Run `php artisan octane:reload` after a production deployment so long-lived workers load the new code.

## API

Create a guest conversation:

```bash
curl -X POST http://127.0.0.1:8000/api/conversations \
  -H 'Accept: application/json'
```

Save the returned `data.id` and `data.token`. The token is returned once.

Restore the conversation and message history:

```bash
curl http://127.0.0.1:8000/api/conversations/CONVERSATION_ID \
  -H 'Accept: application/json' \
  -H 'Authorization: Bearer GUEST_TOKEN'
```

Send a guest message:

```bash
curl -X POST http://127.0.0.1:8000/api/conversations/CONVERSATION_ID/messages \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer GUEST_TOKEN' \
  -d '{"body":"Hello"}'
```

Operator authentication uses expiring, revocable Laravel Sanctum Bearer tokens. Create an account interactively with `php artisan operator:create`; revoke all its device tokens with `php artisan operator:revoke-tokens operator@example.com`. Tokens have only `chat:read` and `chat:reply` abilities and default to 90 days (`OPERATOR_TOKEN_TTL_DAYS`).

```bash
curl -X POST https://chat.zakacoding.dev/api/operator/auth/login \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"email":"operator@example.com","password":"REPLACE_ME","device_name":"Zaka iPhone"}'
curl https://chat.zakacoding.dev/api/operator/auth/me \
  -H 'Accept: application/json' -H 'Authorization: Bearer REPLACE_ME'
```

Use the returned token for the operator conversation endpoints and `POST /api/operator/broadcasting/auth` (read ability). Reply and close/reopen operations require `chat:reply`. Logout is `DELETE /api/operator/auth/logout` and revokes only the current device. The static frontend should keep the token in runtime device storage, never in the build or a URL. Configure `CORS_ALLOWED_ORIGINS` and `REVERB_ALLOWED_ORIGINS` with `https://zakacoding.github.io` plus explicit local origins; credentials remain disabled.

### Work desk presence

The portfolio's Work page uses the existing Reverb app on the dedicated `presence-work.desk` channel. `POST /api/work/desk/join` accepts a display name, normalizes it, and returns an encrypted one-hour guest credential with a fresh member ID for each tab. The frontend keeps this credential only in memory. `POST /api/work/desk/broadcasting/auth` accepts only that credential and only authorizes `presence-work.desk`; chat and operator tokens cannot join it. Presence member info is the source of displayed names. `POST /api/work/desk/cursor` validates normalized coordinates (or `active: false`) and broadcasts an immediate `work.cursor` event tagged with the authenticated member ID. Cursor events contain no names and no Work identity or position is stored in the chat database.

The Work page now lives at `https://zakacoding.dev/portfolio/`. No new secret is required on zc-ovh: `REVERB_ALLOWED_ORIGINS` and `CORS_ALLOWED_ORIGINS` in `/opt/ws-chat/.env` already list `zakacoding.dev`, `www.zakacoding.dev` and `zakacoding.github.io`; keep them to those. The per-IP limits below read the client IP through `TRUSTED_PROXIES`, like the chat limits. The current Reverb `accept_client_events_from=members` setting supports chat typing; Work cursor positions use the authenticated HTTP relay instead. Reverb's 10 KB message and request limits remain in place; Work joins, auth, and position posts have separate per-IP or per-credential limits (6/minute, 30/minute, and 15/second respectively).

Manual check before release: open Work in two independent browser sessions and confirm neither subscribes before joining; join with different names, move one pointer over the board, and verify the other sees its name but the sender does not. Leave, close a tab, and disconnect one session to confirm presence cleanup. Check idle hiding, resize, scroll, duplicate tabs, invalid names, and rejected chat-token authorization. Run `php artisan test --compact tests/Feature/Broadcasting/WorkDeskPresenceTest.php` as part of review.

## Realtime contract

Authorize private subscriptions at `POST /broadcasting/auth` for guests, or `POST /api/operator/broadcasting/auth` for operators. Guests send their conversation bearer token; operators send the Sanctum bearer token.

- Private channel: `private-conversation.{conversationId}`
- Laravel/Echo channel name: `conversation.{conversationId}`
- Event name: `message.created`

The event data is exactly the REST message resource:

```json
{
  "id": "...",
  "conversation_id": "...",
  "sender": {
    "type": "guest",
    "name": null
  },
  "body": "Hello",
  "created_at": "..."
}
```

Guest credentials contain 256 bits of random entropy and are encoded as URL-safe base64. Only a SHA-256 digest is stored. Every lookup includes both the requested conversation and token digest, and the token is never included in message or event payloads.

## AI first responder

An AI assistant can answer visitors until Zaka joins. It is off unless `AI_ENABLED=true` **and** the conversation was created with `POST /api/conversations` and `{"ai": true}` (only the homepage sidebar sends it; other chats stay human-only). Conversation resources expose `ai_enabled`, `ai_active` and `ai_paused_at`.

When a visitor sends a new message to an active conversation, the queued `GenerateAiReply` job broadcasts `assistant.typing` (`{"typing": true}`, then `false` if no reply is stored) on `private-conversation.{id}`, posts the last `AI_HISTORY` messages to `AI_URL` with `Authorization: Bearer AI_SECRET` as `{"conversation_id": "...", "messages": [{"role": "visitor|assistant|zaka", "body": "..."}]}`, and stores the `reply` of the `200` response as a message from the `assistant` participant ("Zaka's AI"), broadcast as a normal `message.created`. A reply is skipped if the visitor wrote again meanwhile (the later message gets its own reply) or the AI was paused. Failures and timeouts are logged without message text and not retried; the visitor just waits for Zaka. Assistant messages never send "Zaka replied" pushes. Each conversation gets at most `AI_MAX_REPLIES` AI replies.

Handoff: the first operator reply pauses the AI for that conversation. The operator can also pause or resume it with `PATCH /api/operator/conversations/{id}` and `{"ai_paused": true|false}` (`status` is optional when `ai_paused` is sent).

| Key | Default | Purpose |
| --- | --- | --- |
| `AI_ENABLED` | `false` | Global switch |
| `AI_URL` | | Reply endpoint |
| `AI_SECRET` | | Bearer secret sent to `AI_URL` |
| `AI_TIMEOUT` | `25` | HTTP timeout in seconds (capped at 40, below the job timeout) |
| `AI_MAX_REPLIES` | `20` | AI replies per conversation |
| `AI_HISTORY` | `20` | Messages sent as context |

## Tests

```bash
php artisan test --compact
```

## Fly.io deployment

The included `Dockerfile` and `fly.toml` run Octane, Reverb, and the database queue worker in one supervised Fly Machine. Caddy routes `/app/*` and `/apps/*` to Reverb and all other traffic to Laravel. SQLite lives at `/data/database.sqlite` on the encrypted `ws_chat_data` volume; automatic daily snapshots are retained for 14 days.

The deployment intentionally stays at one Machine because a Fly volume attaches to one Machine and this application uses SQLite. Keep `auto_stop_machines = "off"` so WebSocket connections and queued broadcasts remain available.

Install and authenticate the Fly CLI, then create and deploy the application:

```bash
fly auth login
fly apps create ws-chat-zakacoding
fly volumes create ws_chat_data --region sin --size 1 --snapshot-retention 14 -a ws-chat-zakacoding

fly secrets set -a ws-chat-zakacoding \
  APP_KEY="$(php artisan key:generate --show)" \
  REVERB_APP_ID="$(php -r 'echo bin2hex(random_bytes(16));')" \
  REVERB_APP_KEY="$(php -r 'echo bin2hex(random_bytes(16));')" \
  REVERB_APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"

fly deploy -a ws-chat-zakacoding
fly status -a ws-chat-zakacoding
```

The container creates the SQLite file, runs `php artisan migrate --force`, caches Laravel configuration and routes, and then starts all three services. Configure `REVERB_ALLOWED_ORIGINS` with `fly secrets set` when the production frontend origin is known.

## Production (zc-ovh)

Since 7 Dec 2026 the backend runs at `https://chat.zakacoding.dev` on the shared OVH VPS, not Fly (the Fly account is suspended). Files live in `deploy/ovh/`:

- `compose.yaml` — compose project `ws-chat` in `/opt/ws-chat`, joined to the host Caddy network `zakacoding-cloud_edge` as `ws-chat:8080`; limits 384 MB RAM (no swap), 1 CPU, 256 pids; SQLite in the `ws_chat_data` volume.
- `env.example` — template for `/opt/ws-chat/.env` (root, mode 600). `TRUSTED_PROXIES` lets rate limits see the real client IP, which Caddy takes from `CF-Connecting-IP`.
- `Caddyfile.snippet` — the site block in the host Caddyfile, behind the shared Cloudflare origin guard.

Release: build the image with `--label org.opencontainers.image.revision=<sha>`, `docker save` → `scp` → `docker load` on the host, update `WS_CHAT_IMAGE` in `/opt/ws-chat/.env` and run `sudo docker compose up -d` in `/opt/ws-chat`. Create the operator with `sudo docker compose exec ws-chat runuser -u www-data -- php artisan operator:create`.
