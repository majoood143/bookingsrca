# SMS agent

Sends the booking site's SMS through a mobile phone on your local network. The live site cannot
reach the phone, so this script runs on a laptop on the same network, fetches waiting messages over
HTTPS, sends them through the phone and reports back.

## Setup

1. On the site: **Admin → Settings → General Settings → Messaging → SMS Fallback**
   - Switch on "Use SMS when WhatsApp cannot send".
   - Choose **Mobile phone through a laptop**.
   - Enter the phone's address, e.g. `http://192.168.1.50:8080`, and save.
   - Copy the **Laptop token**.
2. Copy this folder to the laptop. It needs PHP 8.1 or newer with curl (`php -v`, `php -m`).
   On Windows, get PHP as described in `print-agent/README.md`, step 1.
3. Copy `config.example.ini` to `config.ini` and fill in the site address and the token.
4. Start it and leave it running:
   - Mac: `caffeinate -i php sms-agent.php` (keeps the Mac awake; keep the lid open)
   - Windows / Linux: `php sms-agent.php`

Press Ctrl+C to stop it.

## If the phone's IP address changes

Change it in General Settings on the site. Nothing changes on the laptop: messages that could not
reach the phone stay in the queue and go to the new address.

## What the Message log shows

| Status | Meaning |
|---|---|
| queued | Waiting for the laptop |
| sending | The laptop has it |
| sent | The phone said it was sent |
| failed | The phone refused it |
| expired | Not sent in time: 5 minutes for one-time codes, 24 hours for the rest |
| unknown | The laptop or the phone stopped answering midway. It may have been sent, so it is not sent again |
| retried | It did not go out and staff sent it again; the new try has its own row |

Failed, expired and unknown messages can be sent again with **Retry** in the Message log, except one-time codes.

One-time codes are refused at once when the laptop has not been seen for a minute.
What the script does is also written to `agent.log`, without phone numbers or texts.
