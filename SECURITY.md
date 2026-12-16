# Security policy

This repository holds the chat backend behind the chat on [zakacoding.dev](https://zakacoding.dev). If you find a security problem in it, please tell me privately before you tell anyone else.

## How to report

Email **hello@zakacoding.dev** with "Security" in the subject. Please include:

- what you found and where (an endpoint, a file and line, or a request);
- the steps to reproduce it;
- what an attacker could do with it.

Please don't open a public issue or pull request for a security problem.

## What happens next

- I reply within 3 working days to confirm I have your report.
- I tell you whether I can reproduce it, and when I expect to fix it.
- When it is fixed, I let you know. If you like, I credit you in the fix.

This is a personal project. There is no bug bounty.

## In scope

- The chat API and its real-time connection.
- The operator desk and its sign-in.
- The AI first responder in `worker/`.
- The code in this repository.

Problems I most want to hear about:

- reading or writing someone else's conversation;
- getting into the operator desk;
- getting around the chat's limits or its bot check;
- making the AI reveal other visitors' messages or anything that isn't public.

## Out of scope

- Getting the AI to say something odd or wrong. That is a known limit of AI replies, not a vulnerability, unless it leaks data.
- Reports from automated scanners with no shown impact.
- Missing best-practice headers with no shown impact.
- Denial of service or load testing.
- Social engineering, phishing or physical attacks.
- Third-party services the chat uses, such as Cloudflare. Please report those to their owners.

## Testing

Please test gently:

- Use only your own conversations and data.
- Don't access, change or delete anyone else's data.
- Don't send large volumes of messages.
- Don't try to sign in to the operator desk by guessing passwords.
- Stop and report as soon as you have shown the problem.

If you act in good faith and follow this policy, I won't pursue legal action against you for your research.
