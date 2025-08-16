=== ElevenLabs Conversation Notifier ===
Contributors: fahdaslam
Tags: elevenlabs, ai, webhook, email, notifier
Requires at least: 6.2
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 0.7.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Receive email alerts when an ElevenLabs Agent conversation ends. Secure via URL token or HMAC, with logs, rate limiting, and tidy summaries.

== Description ==
ElevenLabs Conversation Notifier listens for webhook events from ElevenLabs Agents and sends a formatted email containing:

* Conversation status
* Agent ID
* End time & duration
* Call summary & title
* Termination reason & error
* Transcript messages
* Optional raw JSON payload

Also logs webhook events (last 50) for review in the WordPress admin.

== Installation ==
1. Upload the `elevenlabs-conversation-notifier` folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Go to **Settings → ElevenLabs Notifier** to configure.
4. Copy the provided webhook URL (with `?el_token=...`) into your ElevenLabs Agent webhook settings.
5. Optionally set a Shared Secret for providers that support HMAC.

== Changelog ==

= 0.7.0 =
* Added URL token security + IP rate limiting.
* Kept optional HMAC verification for other providers.

== Frequently Asked Questions ==
= Does this require a shared secret? =
No. ElevenLabs does not allow custom webhook secrets. Use the URL token provided by the plugin.

= Can I see the webhook payloads? =
Yes. Enable "Include Raw Payload" to include them in emails, and view them in Webhook Logs.
