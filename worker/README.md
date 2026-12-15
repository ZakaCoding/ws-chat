# zc-chat-ai

Cloudflare Worker that writes the AI first-responder replies for the
zakacoding.dev chat. Only ws-chat calls it (`GenerateAiReply`, see the
"AI first responder" section of the main README); browsers never do.

- `POST /v1/reply` with `Authorization: Bearer <CHAT_AI_SECRET>` and
  `{"conversation_id": "...", "messages": [{"role": "visitor|assistant|zaka", "body": "..."}]}`
  (last message from the visitor, at most 30 messages). Returns
  `{"reply": "...", "model": "..."}`, or 401 / 422 / 502.
- `GET /health` returns `{"ok": true}`.
- Models: `@cf/google/gemma-4-26b-a4b-it`, falling back to
  `@cf/zai-org/glm-4.7-flash` (another vendor, in case one is retired).
- Inference goes through the AI Gateway `zakacoding-chat` (log payloads off,
  cache off, spend caps $1/day and $10/month). Do not point it at Craft's
  `studio-agent` gateway.
- What the AI knows about Zaka is `src/persona.mjs`: public wording only.
  Update it when a fact changes.

```sh
npm test                                  # node:test, no network
npx wrangler secret put CHAT_AI_SECRET    # same value as AI_SECRET in ws-chat
npx wrangler deploy
```
