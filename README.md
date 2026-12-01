<div align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="./images/siteicons/walloswhite.png">
    <source media="(prefers-color-scheme: light)" srcset="./images/siteicons/wallos.png">
    <img alt="Wallos" src="./images/siteicons/wallos.png">
  </picture>

  <p>Wallos: Open-Source Personal Subscription Tracker</p>

  [![Stars](https://img.shields.io/github/stars/ellite/Wallos?style=flat-square)](https://github.com/ellite/Wallos)
  [![Docker](https://img.shields.io/docker/pulls/bellamy/wallos?style=flat-square)](https://hub.docker.com/r/bellamy/wallos)
  [![GitHub contributors](https://img.shields.io/github/contributors/ellite/Wallos?style=flat-square)](https://github.com/ellite/Wallos/graphs/contributors)
  [![GitHub Sponsors](https://img.shields.io/github/sponsors/ellite?style=flat-square)](https://github.com/sponsors/ellite)
  [![Discord](https://img.shields.io/discord/1237073478910214235?logo=discord&style=flat-square)](https://discord.gg/anex9GUrPW)
</div>

> [!NOTE]
> **About this fork**: This repository is an enhanced fork of [Wallos by @ellite](https://github.com/ellite/Wallos) introducing native **Income Tracking ("Прихід") & Net Cashflow** while maintaining 100% backward compatibility and adhering to Wallos's design system.
> If you are looking for the upstream subscriptions-only tracker, visit [ellite/Wallos](https://github.com/ellite/Wallos).

## Table of Contents

- [🌟 What's New in this Fork (Income Tracking)](#-whats-new-in-this-fork-income-tracking)
- [🔧 Upstream Improvements & Bugfixes Cherry-Picked](#-upstream-improvements--bugfixes-cherry-picked)
- [Quick Start (This Fork)](#quick-start-this-fork)
- [Introduction](#introduction)
- [Features](#features)
- [Demo](#demo)
- [Getting Started](#getting-started)
  - [Prerequisites](#prerequisites)
    - [Baremetal](#baremetal)
    - [Docker](#docker)
  - [Installation](#installation)
    - [Baremetal](#baremetal-1)
      - [Updating](#updating)
    - [Docker](#docker-1)
    - [Docker-Compose](#docker-compose)
- [Usage](#usage)
- [Screenshots](#screenshots)
- [OIDC](#oidc)
- [AI Recommendations](#ai-recommendations)
- [API Documentation](#api-documentation)
- [Contributing](#contributing)
  - [Contributors](#contributors)
  - [Translations](#translations)
- [License](#license)
- [Links](#links)

## 🌟 What's New in this Fork (Income Tracking)

This fork extends Wallos into a complete two-way personal cashflow manager by introducing native **Income Tracking** alongside subscription expenses:

- **Symmetric Income Management (`income.php`)**: Track salary, freelance payouts, dividends, tax returns, and one-off receipts with the exact same UX, filtering, sorting, grid/list layouts, and categorization you love in Wallos.
- **Confirmation Workflow**:
  - **Regular income**: Cycle confirmation with one-click "Mark as Received" / "Undo" actions.
  - **One-time income (`cycle = 5`)**: Choose between automatic confirmation on the expected date or manual receipt tracking.
  - Quick-action banner on the Dashboard displaying payments awaiting confirmation.
- **Net Cashflow & Financial Balance**:
  - **Dashboard**: Real-time summary cards for Total Incomes, Total Expenses, and Net Balance (`Income − Expenses`).
  - **Calendar**: Color-coded events for both scheduled incomes and expenses with day-by-day cashflow totals.
  - **Statistics**: Interactive monthly comparison charts (Income vs Expense bars) and yearly financial overview.
- **Budget from Income**: Option in Settings to automatically base your monthly spending budget on your actual income (`budget_from_income`).
- **Seamless Ecosystem Integration**:
  - Dedicated iCal calendar feed (`endpoints/income/exportcalendar.php`).
  - Full REST API (`/api/income/*`) with API key authentication.
  - Complete JSON & CSV backup export/import compatibility.
  - Light & Dark theme support across all new components.
  - 27 language dictionaries (with native English & Ukrainian localization).
  - 100% backward compatible: original subscriptions database and workflows remain untouched.

### Screenshots

| Dashboard & Net Balance | Income Grid |
| :---: | :---: |
| ![Dashboard](.agents/docs/screenshots/dashboard_dark.png) | ![Income Grid](.agents/docs/screenshots/income_grid_dark.png) |

| Income Details & Actions | Monthly Cashflow Stats |
| :---: | :---: |
| ![Income Details](.agents/docs/screenshots/income_details_popup.png) | ![Stats](.agents/docs/screenshots/stats_dark.png) |

---

### 🔧 Upstream Improvements & Bugfixes Cherry-Picked

In addition to Income Tracking, this fork incorporates essential fixes and improvements from upstream pull requests (tested and adapted for full backward compatibility and security):

- **[PR #1315](https://github.com/ellite/Wallos/pull/1315) — Dashboard Currency Conversion**: Converts preview prices on dashboard tiles (Overdue, Upcoming Payments, Upcoming Cancellations, and Upcoming Incomes) into the user's main currency when `convert_currency` is enabled.
- **[PR #1316](https://github.com/ellite/Wallos/pull/1316) — Calendar-Month Amount Due**: Restores the clear "Amount due this month" metric on the dashboard whether or not a rolling payment period budget is active.
- **[PR #1318](https://github.com/ellite/Wallos/pull/1318) — Exclude Yearly Plans from Monthly Cost**: Adds an opt-in toggle under Settings → Experience to exclude annual subscriptions from the monthly cost calculation (for users who prefer monthly costs to reflect only recurring monthly expenses), while keeping them in yearly totals.

---

### Quick Start (This Fork)

To run this fork with Income tracking enabled:

#### Option A: Docker Compose (Recommended)

```bash
# 1. Clone this repository
git clone https://github.com/Nathair/Wallos.git
cd Wallos

# 2. Start container (pulls prebuilt image ghcr.io/nathair/wallos:latest)
docker compose up -d
```

*(Optional: to build locally from source instead of pulling from GHCR, run `docker compose up -d --build`)*

#### Option B: Standalone Docker Run

```bash
docker run -d --name wallos \
  -v /path/to/config/wallos/db:/var/www/html/db \
  -v /path/to/config/wallos/logos:/var/www/html/images/uploads/logos \
  -e TZ=Europe/Berlin \
  -p 8282:80 \
  --restart unless-stopped \
  ghcr.io/nathair/wallos:latest
```

The application will be accessible at `http://localhost:8282`.

---

## Introduction

Wallos is a powerful, open-source, and self-hostable web application designed to empower you in managing your finances with ease. Say goodbye to complicated spreadsheets and expensive financial software – Wallos simplifies the process of tracking expenses and helps you gain better control over your financial life.

## Features

- Subscription Management: Keep track of your recurring subscriptions and payments, ensuring you never miss a due date.
- Category Management: Organize your expenses into customizable categories, enabling you to gain insights into your spending habits.
- Multi-Currency support: Wallos supports multiple currencies, allowing you to manage your finances in the currency of your choice.
- Currency Conversion: Integrates with the Fixer API so you can get exchange rates and see all your subscriptions on your main currency.
- Data Privacy: As a self-hosted application, Wallos ensures that your financial data remains private and secure on your own server.
- Customization: Tailor Wallos to your needs with customizable categories, currencies, themes and other display options.
- Sorting Options: Allowing you to view your subscriptions from different perspectives.
- Logo Search: Wallos can search the web for the logo of your subscriptions if you don't have them available for upload.
- Mobile view: Wallos on the go.
- Statistics: Another perspective into your spendings.
- Notifications:  Wallos supports multiple notification methods (email, discord, pushover, telegram, gotify and webhooks). Get notified about your upcoming payments.
- Multi Language support.
- OIDC with OAuth
- AI Recommendations with ChatGPT, Gemini, OpenRouter, a local Ollama or any OpenAI-compatible API

## Demo

If you want to try Wallos, a demo is available at [https://demo.wallosapp.com](https://demo.wallosapp.com).  
The database is reset every 2 hours.  
To access the demo use the following credentials:

```python
Username: demo  
Password: demo
```

## Getting Started

See instructions to run Wallos below.

### Prerequisites

#### Baremetal

- NGINX or APACHE websever running
- SQLite 3.16.0 or newer (including the SQLite library used by PHP).
- PHP 8.3 with the following modules enabled:
    - curl
    - dom
    - gd
    - intl
    - openssl
    - sqlite3
    - zip
    - mbstring
    - fpm

#### Docker

- Docker

### Installation

#### Baremetal

1. Download or clone this repo and move the files into your web root - usually `/var/www/html`
2. Rename `/db/wallos.empty.db` to `/db/wallos.db`
3. Open the app in your browser — migrations run automatically on the registration page
4. Add the following scripts to your cronjobs with `crontab -e`

```bash
0 1 * * * php /var/www/html/endpoints/cronjobs/updatenextpayment.php >> /var/log/cron/updatenextpayment.log 2>&1
0 2 * * * php /var/www/html/endpoints/cronjobs/updateexchange.php >> /var/log/cron/updateexchange.log 2>&1
0 8 * * * php /var/www/html/endpoints/cronjobs/sendcancellationnotifications.php >> /var/log/cron/sendcancellationnotifications.log 2>&1
0 9 * * * php /var/www/html/endpoints/cronjobs/sendnotifications.php >> /var/log/cron/sendnotifications.log 2>&1
*/2 * * * * php /var/www/html/endpoints/cronjobs/sendverificationemails.php >> /var/log/cron/sendverificationemail.log 2>&1
*/2 * * * * php /var/www/html/endpoints/cronjobs/sendresetpasswordemails.php >> /var/log/cron/sendresetpasswordemails.log 2>&1
0 */6 * * * php /var/www/html/endpoints/cronjobs/checkforupdates.php >> /var/log/cron/checkforupdates.log 2>&1
30 1 * * 1 php /var/www/html/endpoints/cronjobs/storetotalyearlycost.php >> /var/log/cron/storetotalyearlycost.log 2>&1
30 3 * * 1 php /var/www/html/endpoints/cronjobs/generaterecommendations.php weekly >> /var/log/cron/generaterecommendations.log 2>&1
0 4 1 * * php /var/www/html/endpoints/cronjobs/generaterecommendations.php monthly >> /var/log/cron/generaterecommendations.log 2>&1
```

5. If your web root is not `/var/www/html/` adjust the cronjobs above accordingly.
6. **Apache only:** the repo ships a `.htaccess` that denies access to `db/` and `.tmp/` and to `*.db` files. Make sure your virtual host has `AllowOverride All` so it is honored, and check that `https://your-host/db/wallos.db` returns 403. Without it the whole database, including password hashes, can be downloaded. NGINX users get the same protection from the shipped `nginx.conf`.

#### Updating

1. Re-download the repo and move the files into the correct folder or do `git pull` (if you used git clone before)
2. Check the [Prerequisites](#baremetal) and install / enable the missing ones, if any.
3. Run http://domain.example/endpoints/db/migrate.php if you are logged in, or via CLI run:
```bash
php /var/www/html/endpoints/db/migrate.php
```

#### Docker

```bash
docker run -d --name wallos -v /path/to/config/wallos/db:/var/www/html/db \
-v /path/to/config/wallos/logos:/var/www/html/images/uploads/logos \
-e TZ=Europe/Berlin -p 8282:80 --restart unless-stopped \
bellamy/wallos:latest
```

Disable healthcheck (optional, e.g., for Docker <25 or faster startup reporting):

```bash
docker run -d --name wallos -v /path/to/config/wallos/db:/var/www/html/db \
-v /path/to/config/wallos/logos:/var/www/html/images/uploads/logos \
-e TZ=Europe/Berlin -p 8282:80 --restart unless-stopped \
--health-cmd=NONE \
bellamy/wallos:latest
```

### Docker Compose

```yaml
services:
  wallos:
    container_name: wallos
    image: ghcr.io/nathair/wallos:latest
    # Uncomment the line below to build locally from source:
    # build: .
    ports:
      - "8282:80/tcp"
    environment:
      TZ: 'America/Toronto'
    # Volumes store your data between container upgrades
    volumes:
      - './db:/var/www/html/db'
      - './logos:/var/www/html/images/uploads/logos'
    restart: unless-stopped
```

Disable healthcheck (optional, e.g., for Docker <25 or faster startup reporting):

```
services:
  wallos:
    container_name: wallos
    image: bellamy/wallos:latest
    ports:
      - "8282:80/tcp"
    environment:
      TZ: 'America/Toronto'
    volumes:
      - './db:/var/www/html/db'
      - './logos:/var/www/html/images/uploads/logos'
    restart: unless-stopped
    healthcheck:
      test: ["NONE"]
```

## Usage

Just open the browser and open `ip:port` of the machine running wallos.  
On the first time you run wallos a user account must be created.  
Go to settings and personalise your Avatar and add members of your household. While there add / remove any categories and currencies.  
Get a free API Key from [Fixer](https://fixer.io/#pricing_plan) and add it in the settings.  
If you want to trigger an Update of the exchange rates, change your main currency after adding the API Key, and then change it back to your preferred one.  

## Screenshots

![Screenshot](screenshots/wallos-subscriptions-light.png)

<details>
<summary>See more screenshots</summary>

![Screenshot](screenshots/wallos-subscriptions-dark.png)

![Screenshot](screenshots/wallos-subscriptions-popup.png)

![Screenshot](screenshots/wallos-dashboard-light.png)

![Screenshot](screenshots/wallos-dashboard-dark.png)

![Screenshot](screenshots/wallos-stats.png)

![Screenshot](screenshots/wallos-calendar.png)

![Screenshot](screenshots/wallos-form.png)

![Screenshot](screenshots/wallos-subscriptions-mobile-light.png) ![Screenshot](screenshots/wallos-subscriptions-mobile-dark.png)

![Screenshot](screenshots/wallos-subscriptions-mobile-sheet.png)

![Screenshot](screenshots/wallos-dashboard-mobile-light.png) ![Screenshot](screenshots/wallos-dashboard-mobile-dark.png)

</details>

## OIDC

OIDC can be enabled on the Admin page and can be used with providers that support OAuth.
Wallos can also resolve OIDC settings declaratively from environment variables. When an `OIDC_*` variable is set, it overrides the corresponding database value at runtime without rewriting the database.

If `OIDC_ISSUER` is set, Wallos will fetch `/.well-known/openid-configuration` at runtime and use discovery for the authorization, token, and user info endpoints unless a more specific endpoint variable is also set.

| Environment Variable | UI Equivalent |
| --- | --- |
| `OIDC_ENABLED` | `Enable OIDC/OAuth` |
| `OIDC_PROVIDER_NAME` | `Provider Name` |
| `OIDC_CLIENT_ID` | `Client ID` |
| `OIDC_CLIENT_SECRET` | `Client Secret` |
| `OIDC_CLIENT_SECRET_FILE` | `Client Secret` |
| `OIDC_ISSUER` | No direct UI field |
| `OIDC_AUTH_URL` | `Auth URL` |
| `OIDC_TOKEN_URL` | `Token URL` |
| `OIDC_USERINFO_URL` | `User Info URL` |
| `OIDC_REDIRECT_URL` | `Redirect URL` |
| `OIDC_LOGOUT_URL` | `Logout URL` |
| `OIDC_USER_IDENTIFIER` | `User Identifier Field` |
| `OIDC_SCOPES` | `Scopes` |
| `OIDC_AUTO_CREATE_USER` | `Create user automatically` |
| `OIDC_DISABLE_PASSWORD_LOGIN` | `Disable password login` |
| `OIDC_REQUIRE_EMAIL_VERIFIED` | `Require verified email for account linking` |

### SSRF allowlist

Wallos blocks webhook, SMTP, and OIDC endpoint URLs that resolve to private/link-local/loopback addresses unless the host is present in the Security Settings allowlist. Normally that allowlist is edited through the Admin UI, which requires a manual login before OIDC can be used against an identity provider on a private address (e.g. a self-hosted IdP at `auth.example.com`).

Setting the `SSRF_ALLOWLIST` environment variable overrides the database value entirely (same full-override semantics as the `OIDC_*` variables above), so the allowlist can be provisioned on first boot with no manual UI step. It accepts a comma-separated list of hosts/IPs, optionally with a port (e.g. `SSRF_ALLOWLIST=auth.example.com,192.168.1.100:8123`). While set, the Security Settings field in the Admin UI is shown but disabled.

## AI Recommendations

Wallos can ask an AI model for ways to save money on your subscriptions.
Each user sets it up under Settings, in the AI Recommendations section: enable it, choose a provider, then select **Test** to load the available models, pick one and save.

| Provider | Needs |
| --- | --- |
| ChatGPT | An OpenAI API key |
| Gemini | A Google AI Studio API key |
| OpenRouter | An OpenRouter API key |
| Local Ollama | The Ollama URL, e.g. `http://localhost:11434` |
| OpenAI Compatible | The API base URL, e.g. `http://localhost:11434/v1`, and an API key if the server requires one |

**Generate Recommendations** runs it on demand; the run schedule can also repeat it weekly or monthly.
Recommendations are based on your active subscriptions and household members, and appear on the dashboard.
Local models can take up to five minutes to respond, especially while loading. The bundled NGINX configuration allows 330 seconds for AI generation; if you run another reverse proxy in front of Wallos, give that route the same timeout.
When AI is enabled with a model saved and the interface language is not English, the categories section of the settings page can also translate category names into that language.

A local Ollama or OpenAI-compatible server on a private address is blocked unless its host is in the [SSRF allowlist](#ssrf-allowlist).
For any user other than the first (admin) account, the admin also has to enable **Allow standard users to use the Webhook Allowlist** in the Security Settings. The host still has to be in the allowlist; enabling the setting alone is not enough.

## API Documentation

Wallos provides a comprehensive API that allows you to interact with the application programmatically. The API documentation is available at [https://api.wallosapp.com/](https://api.wallosapp.com/).

## Contributing

Feel free to open Pull requests with bug fixes and features. I'll do my best to keep an eye on those.  
Feel free to open issues with bug reports or feature requests. Bug fixes will take priority.  
I welcome contributions from the community and look forward to working with you to improve this project.

### Contributors

<a href="https://github.com/ellite/wallos/graphs/contributors">
  <img src="https://contrib.rocks/image?repo=ellite/wallos" />
</a>

### Translations

If you want to contribute with a translation of wallos:
- Add your language code to `includes/i18n/languages.php` in the format `"en" => ["name" => "English", "dir" => "ltr"],`. Please use the original language name and not the english translation.
- Create a copy of the file `includes/i18n/en.php` and rename it to the language code you used above. Example: pt.php for "pt" => ["name" => "Português", "dir" => "ltr"],.
- Translate all the values on the language file to the new language. (Incomplete translations will not be accepted).
- Create a copy of the file `scripts/i18n/en.js` and rename it to the language code you used above. Example: pt.js for "pt" => ["name" => "Português", "dir" => "ltr"],.
- Translate all the values on the language file to the new language. (Incomplete translations will not be accepted).

## License

This project is licensed under the [GNU General Public License, Version 3](LICENSE.md) - see the [LICENSE.md](LICENSE.md) file for details.

### Why GPLv3?

I chose the GNU General Public License version 3 (GPLv3) for this project because it ensures that the software remains open source and freely available to the community. GPLv3 mandates that any derivative works or modifications must also be released under the same license, promoting the principles of software freedom.

I strongly believe in the importance of open source software and the collaborative nature of development, and I invite contributors to help improve this project.

## Links

- The author: [henrique.pt](https://henrique.pt)
- Wallos Landingpage: [wallosapp.com](https://wallosapp.com)
- Join the conversation: [Discord Server](https://discord.gg/anex9GUrPW)
