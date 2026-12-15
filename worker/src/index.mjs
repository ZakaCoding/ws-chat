// zc-chat-ai: writes the AI first-responder replies for the zakacoding.dev chat.
// Only ws-chat calls it (Bearer CHAT_AI_SECRET); browsers never do, so the
// site's CSP does not list it. Inference runs on Workers AI through the
// dedicated AI Gateway (logs off, its own $1/day and $10/month spend caps).
import { SYSTEM_PROMPT } from './persona.mjs';

export const MODELS = [
  '@cf/google/gemma-4-26b-a4b-it',
  // A fallback from another vendor: Cloudflare retires models (Craft was down
  // 20 Nov – 5 Dec 2026 when one went away).
  '@cf/zai-org/glm-4.7-flash',
];

const ROLES = { visitor: 'user', assistant: 'assistant', zaka: 'user' };
const MAX_MESSAGES = 30;
const MAX_BODY = 4096;
const MAX_TOTAL = 24_000;
const MAX_REPLY = 1200;

const json = (status, body) => new Response(JSON.stringify(body), {
  status,
  headers: { 'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-store' },
});

// Constant-time comparison of the shared secret.
async function authorized(request, secret) {
  if (!secret) return false;
  const header = request.headers.get('authorization') || '';
  const given = header.startsWith('Bearer ') ? header.slice(7) : '';
  const encoder = new TextEncoder();
  const [a, b] = await Promise.all([given, secret].map((value) => crypto.subtle.digest('SHA-256', encoder.encode(value))));
  const x = new Uint8Array(a);
  const y = new Uint8Array(b);
  let diff = 0;
  for (let i = 0; i < x.length; i += 1) diff |= x[i] ^ y[i];
  return diff === 0 && given.length > 0;
}

export function validate(payload) {
  const messages = payload?.messages;
  if (!Array.isArray(messages) || messages.length === 0 || messages.length > MAX_MESSAGES) return null;
  let total = 0;
  for (const message of messages) {
    if (!message || !Object.hasOwn(ROLES, message.role) || typeof message.body !== 'string') return null;
    if (message.body.length === 0 || message.body.length > MAX_BODY) return null;
    total += message.body.length;
  }
  if (total > MAX_TOTAL || messages.at(-1).role !== 'visitor') return null;
  return messages;
}

// The visitor and Zaka both arrive as "user" turns, so Zaka's are labelled;
// consecutive user turns are merged, which every chat template accepts.
export function toChat(messages) {
  const chat = [{ role: 'system', content: SYSTEM_PROMPT }];
  for (const { role, body } of messages) {
    const content = role === 'zaka' ? `[Zaka, in the chat]: ${body}` : body;
    const mapped = ROLES[role];
    const last = chat.at(-1);
    if (last.role === mapped && mapped === 'user') last.content += `\n\n${content}`;
    else chat.push({ role: mapped, content });
  }
  return chat;
}

// Workers AI returns either { response } or an OpenAI-style { choices }. A
// reply cut off by the token limit is not sent: the next model gets a go.
export function readReply(result) {
  if (result?.choices?.[0]?.finish_reason === 'length') return '';
  const text = typeof result?.response === 'string'
    ? result.response
    : result?.choices?.[0]?.message?.content;
  if (typeof text !== 'string') return '';
  return text.replace(/<think>[\s\S]*?<\/think>/g, '').trim().slice(0, MAX_REPLY);
}

export async function reply(env, messages) {
  const chat = toChat(messages);
  for (const model of MODELS) {
    try {
      const result = await env.AI.run(
        model,
        // Both models think before answering unless told not to, and the
        // thinking would eat the token budget (a reply was cut mid-sentence).
        { messages: chat, max_tokens: 500, temperature: 0.4, chat_template_kwargs: { enable_thinking: false } },
        { gateway: { id: env.AI_GATEWAY_ID || 'zakacoding-chat', skipCache: true } },
      );
      const text = readReply(result);
      if (text) return { reply: text, model };
    } catch (error) {
      console.warn('model failed', model, error?.message || String(error));
    }
  }
  return null;
}

export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    if (request.method === 'GET' && url.pathname === '/health') return json(200, { ok: true });
    if (url.pathname !== '/v1/reply') return json(404, { error: 'not_found' });
    if (request.method !== 'POST') return json(405, { error: 'method_not_allowed' });
    if (!(await authorized(request, env.CHAT_AI_SECRET))) return json(401, { error: 'unauthorized' });

    let payload;
    try { payload = await request.json(); } catch { return json(400, { error: 'invalid_json' }); }
    const messages = validate(payload);
    if (!messages) return json(422, { error: 'invalid_messages' });

    const result = await reply(env, messages);
    if (!result) return json(502, { error: 'no_reply' });
    return json(200, result);
  },
};
