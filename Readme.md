# ElevenLabs Conversation Notifier

[![License: GPL v2](https://img.shields.io/badge/License-GPL_v2-blue.svg)](https://www.gnu.org/licenses/gpl-2.0.html)
[![WordPress Tested](https://img.shields.io/badge/WordPress-6.8-brightgreen.svg)](https://wordpress.org)

Receive instant email alerts whenever an **ElevenLabs Agent conversation ends**.  
Built for security, reliability, and tidy summaries.  

 *Now pending approval on the official WordPress plugin repository.*  

---

##  Features

-  Sends a formatted email with:
  - Conversation status
  - Agent ID
  - End time & duration
  - Call summary & title
  - Termination reason & error
  - Transcript messages
  - Optional raw JSON payload
-  Secure with URL token or HMAC
-  Logs the last 50 webhook events in WP Admin
-  Built-in rate limiting
-  Tested up to WordPress 6.8 / PHP 7.4+

---

##  Installation

1. Download or clone this repo:
   ```bash
   git clone https://github.com/YOUR-USERNAME/elevenlabs-conversation-notifier.git
2. Upload to /wp-content/plugins/ or install via Plugins → Add New → Upload.
3. Activate the plugin from your WordPress dashboard.
4. Configure webhook secret in Settings → ElevenLabs Notifier.

## Usage

-  Add your webhook URL to ElevenLabs → Agents → Webhooks.
-  Copy the secret token/HMAC key from your plugin settings.
-  Test by ending an ElevenLabs conversation — you’ll get an email notification!

## Roadmap

- Free version: Email notifications, logs, rate limiting
- Pro version (planned):
  1. WhatsApp integration
  2. Slack integration
  3. Advanced reporting & analytics

  ## Contributing
- Pull requests are welcome! If you spot an issue, please open an issue with details.

## License
This plugin is licensed under the GPL v2 or later.
You are free to use, modify, and distribute it.

## Support & Updates
- WordPress.org release pending review (expected soon).