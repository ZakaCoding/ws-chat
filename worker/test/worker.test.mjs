import { test } from 'node:test';
import assert from 'node:assert/strict';
import worker, { MODELS, readReply, toChat, validate } from '../src/index.mjs';

const SECRET = 'test-secret';
const call = (body, { auth = `Bearer ${SECRET}`, env = {} } = {}) => worker.fetch(
  new Request('https://x/v1/reply', { method: 'POST', headers: { authorization: auth, 'content-type': 'application/json' }, body: JSON.stringify(body) }),
  { CHAT_AI_SECRET: SECRET, ...env },
);
const ai = (impl) => ({ AI: { run: impl } });
const ok = { messages: [{ role: 'visitor', body: 'Hi, what does Zaka build?' }] };

test('rejects a missing or wrong secret', async () => {
  assert.equal((await call(ok, { auth: '' })).status, 401);
  assert.equal((await call(ok, { auth: 'Bearer nope' })).status, 401);
  const res = await worker.fetch(new Request('https://x/v1/reply', { method: 'POST', body: '{}' }), {});
  assert.equal(res.status, 401, 'no secret configured means nobody gets in');
});

test('validates the messages', () => {
  assert.equal(validate({ messages: [] }), null);
  assert.equal(validate({ messages: [{ role: 'system', body: 'x' }] }), null);
  assert.equal(validate({ messages: [{ role: 'visitor', body: 'x'.repeat(4097) }] }), null);
  assert.equal(validate({ messages: [{ role: 'visitor', body: 'hi' }, { role: 'assistant', body: 'hello' }] }), null, 'last turn must be the visitor');
  assert.ok(validate(ok));
});

test('the system prompt is only ours, and Zaka is labelled', () => {
  const chat = toChat([{ role: 'visitor', body: 'hi' }, { role: 'zaka', body: 'hey, Zaka here' }, { role: 'visitor', body: 'cool' }]);
  assert.equal(chat[0].role, 'system');
  assert.equal(chat.filter((m) => m.role === 'system').length, 1);
  assert.equal(chat.length, 2, 'consecutive user turns merge');
  assert.match(chat[1].content, /\[Zaka, in the chat\]: hey, Zaka here/);
});

test('reads both response shapes and strips thinking', () => {
  assert.equal(readReply({ response: ' Hello ' }), 'Hello');
  assert.equal(readReply({ choices: [{ message: { content: '<think>hmm</think>Hi there' } }] }), 'Hi there');
  assert.equal(readReply({}), '');
  assert.equal(readReply({ choices: [{ finish_reason: 'length', message: { content: 'He builds Design Studio with its' } }] }), '', 'a cut-off reply is dropped');
});

test('replies through the gateway with the first model', async () => {
  const seen = [];
  const res = await call(ok, { env: ai(async (model, input, options) => { seen.push({ model, input, options }); return { response: 'He builds Design Studio.' }; }) });
  assert.equal(res.status, 200);
  assert.deepEqual(await res.json(), { reply: 'He builds Design Studio.', model: MODELS[0] });
  assert.equal(seen[0].options.gateway.id, 'zakacoding-chat');
  assert.equal(seen[0].options.gateway.skipCache, true);
  assert.equal(seen[0].input.max_tokens, 500);
  assert.deepEqual(seen[0].input.chat_template_kwargs, { enable_thinking: false });
});

test('falls back to the second model, then gives up with 502', async () => {
  let calls = 0;
  const res = await call(ok, { env: ai(async (model) => { calls += 1; if (model === MODELS[0]) throw new Error('retired'); return { choices: [{ message: { content: 'Fallback here.' } }] }; }) });
  assert.equal(calls, 2);
  assert.equal((await res.json()).model, MODELS[1]);
  const dead = await call(ok, { env: ai(async () => { throw new Error('down'); }) });
  assert.equal(dead.status, 502);
});

test('only /v1/reply and /health exist', async () => {
  assert.equal((await worker.fetch(new Request('https://x/'), {})).status, 404);
  assert.equal((await worker.fetch(new Request('https://x/health'), {})).status, 200);
  assert.equal((await worker.fetch(new Request('https://x/v1/reply'), {})).status, 405);
});
