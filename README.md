# SmartSave — AI-Powered Personal Finance for Malaysian Students

SmartSave is a web app that helps university students and young adults in Malaysia record income and spending (in **MYR**), set a monthly budget and savings goals, and get **AI-driven insights** about their money. It was built as a **Final Year Project** (BSc (Hons) Information Technology, Sunway University).

It runs on a classic **PHP + Apache + MySQL** stack (XAMPP), with a built-in analysis engine and an optional **Google Gemini** chat coach.

---

## Table of contents
1. [Features](#features)
2. [Tech stack](#tech-stack)
3. [Project structure](#project-structure)
4. [Installation (XAMPP on Windows)](#installation-xampp-on-windows)
5. [Configuration](#configuration)
6. [Enabling the AI coach (Gemini)](#enabling-the-ai-coach-gemini)
7. [How to use the app](#how-to-use-the-app)
8. [How the AI analysis works](#how-the-ai-analysis-works)
9. [Database schema](#database-schema)
10. [Security](#security)
11. [Sharing a temporary demo](#sharing-a-temporary-demo)
12. [Troubleshooting](#troubleshooting)
13. [Limitations](#limitations)

---

## Features

**Accounts**
- Register and log in with email and password.
- Every user sees only their own data.

**Dashboard** (choose any month with the month picker)
- Income, spent so far, net saved, and **savings rate %** = (income − spent) ÷ income. It is negative when spending is higher than income.
- Financial health score (0–100) with a label, and a budget progress bar.
- Spending-by-category chart and a 6-month income vs expenses chart.
- Top AI suggestions and recent transactions.
- Shows **"No data yet"** for months with nothing recorded, instead of a misleading score.

**Transactions**
- Add income or expenses with category, amount, payment method (Cash, Touch 'n Go eWallet, DuitNow QR, Debit Card, Credit Card, Online Banking), date and note.
- Browse month by month and delete entries.

**Goals and budget**
- Set a monthly spending budget.
- Create savings goals with a target amount and deadline, and track progress.
- **Budget alert:** a warning appears once when your spending reaches **90%** of the month's budget.

**AI Insights**
- Month-end spending **forecast** (current month).
- **Anomaly detection** for unusual spending per category.
- **Category trends** compared with your 3-month average.
- **50 / 30 / 20** needs-wants-savings check.
- **Goal projections** (required monthly saving versus what you can afford).
- Written recommendations with estimated potential savings.
- **"Ask the AI coach"**: a Gemini-style chat that answers questions about your finances, can look at other months, and keeps no history after logout.

**Interface**
- Left sidebar navigation with icons (collapses to an icon strip on phones).
- Responsive layout. Charts are bundled locally, so no internet is needed for them.

## Tech stack

| Layer | Technology |
|---|---|
| Frontend | HTML5, CSS3 (grid, variables, media queries), vanilla JavaScript (`fetch` for chat), Chart.js (bundled in `assets/`), inline SVG icons |
| Backend | PHP 8.x on Apache, PDO with prepared statements |
| Database | MySQL / MariaDB (`utf8mb4`), managed with phpMyAdmin |
| AI | Built-in statistical engine (`includes/ai.php`) plus Google Gemini REST API via cURL |
| Authentication | Email + password, `password_hash` (bcrypt), PHP sessions, CSRF tokens |
| Environment | XAMPP (Windows), Cloudflare Tunnel for optional temporary demos |

## Project structure

```
SmartSave/
├── index.php            Landing page
├── register.php         Create an account
├── login.php            Log in (rate-limited)
├── logout.php           Log out and destroy the session (clears chat)
├── dashboard.php        Monthly overview, charts, suggestions
├── transactions.php     Add, list and delete transactions
├── goals.php            Monthly budget and savings goals
├── insights.php         AI analysis and the AI coach chat
├── config.example.php   Settings template (replace the name as config.php)
├── .env.example         Template for the Gemini key (replace the name to .env)
├── includes/
│   ├── bootstrap.php    DB connection, sessions, CSRF, helpers
│   ├── ai.php           Analysis engine and Gemini call
│   ├── header.php       Sidebar layout and 90% budget alert
│   └── footer.php
├── assets/
│   ├── style.css, bundled Chart.js
└── data/schema.sql  
    ├──Database schema (import this)
```

## Installation (XAMPP on Windows)

**Requirements:** XAMPP with Apache, MySQL and PHP 8.0 or newer (including the `curl` and `pdo_mysql` extensions, which are on by default).

1. **Download** this repository (green **Code** button, then **Download ZIP**) and unzip it.
2. Rename the folder to `ai-savings` (or any name) and copy it to `C:\xampp\htdocs\`.
3. Open the **XAMPP Control Panel** and start **Apache** and **MySQL**.
4. **Create the database:** open http://localhost/phpmyadmin, click **Import**, choose `data/schema.sql`, then click **Go**. This creates the `smartsave` database and its tables.
5. **Create your config:** copy `config.example.php` and name the copy `config.php`. The defaults match a standard XAMPP install (host `127.0.0.1`, user `root`, no password).
6. Open **http://localhost/ai-savings/** (use your folder name), click **Sign up**, and start adding transactions.

> `config.php` and `.env` are not in this repository on purpose, because they can hold secrets.

## Configuration

Settings are in `config.php`. Database values are read from environment variables first and fall back to XAMPP defaults.

| Setting | Default | Notes |
|---|---|---|
| `DB_HOST` | `127.0.0.1` | |
| `DB_PORT` | `3306` | |
| `DB_NAME` | `smartsave` | |
| `DB_USER` | `root` | |
| `DB_PASS` | empty | Set it if your MySQL has a password |
| `GEMINI_API_KEY` | empty | Read from `.env` or an environment variable |
| `GEMINI_MODEL` | `gemini-3.5-flash-lite` | Change if Google retires the model |

Spending categories (and whether each is a *need* or a *want*), income categories and payment methods are defined in `config.php` too, and can be edited.

## Enabling the AI coach (Gemini)

The whole site works without a key. Only the chat is disabled.

1. Get a free key at https://aistudio.google.com/apikey.
2. Copy `.env.example` to `.env` in the project root and paste your key:
   ```
   GEMINI_API_KEY=your-real-key
   ```
3. Reload the **AI Insights** page and ask a question.

Privacy: only **summary numbers** (totals, category amounts, scores) are sent to Gemini. Your email, notes and individual transactions are never sent.

## How to use the app (remember to replace the config name and add the API key in .env and change the file name as .env)

1. **Sign up** and log in.
2. Go to **Goals** and set a **monthly budget** (needed for budget alerts and the budget score).
3. Add income and expenses in **Transactions**.
4. Open the **Dashboard** and use the month picker to compare months.
5. Open **AI Insights** for the full analysis and to chat with the coach. Changing the month restarts the chat for that month.

## How the AI analysis works

- **Forecast:** blends the current spending pace (run rate) with your history to estimate month-end spending. For past months, the forecast is the actual total.
- **Anomalies:** a category is flagged when this month's amount is far above its usual level (z-score).
- **50/30/20:** compares needs, wants and savings with the 50/30/20 guideline using your category tags.
- **Goals:** compares the monthly amount a goal needs with your spare monthly capacity.
- **Health score (0–100):** savings rate (40) + budget (30) + needs/wants balance (20) + goals (10). Labels: Excellent ≥ 80, Good ≥ 60, Needs attention ≥ 40, At risk below that.
- If a month has no income yet, the engine may estimate income from past months for suggestions. Empty months show "No data yet".

## Database schema

| Table | Purpose |
|---|---|
| `users` | Name, email, password hash, monthly budget |
| `transactions` | Income and expense records per user (type, category, amount, method, note, date) |
| `goals` | Savings goals (title, target, saved amount, deadline) |
| `rate_events` | Counters used to rate-limit logins and chat requests |

Foreign keys use `ON DELETE CASCADE`, so deleting a user removes their data.

## Security

- Passwords stored with `password_hash` (bcrypt), never in plain text.
- Prepared statements everywhere (protects against SQL injection).
- CSRF token on every form and chat request.
- Output escaped with `htmlspecialchars` (protects against XSS).
- Session cookies are `HttpOnly` and `SameSite=Lax` (and `Secure` over HTTPS).
- Login attempts and chat usage are rate-limited.
- `.htaccess` blocks direct access to `includes/`, `data/`, `config.php` and `.env`, and sets security headers (CSP, `X-Frame-Options`, and others).
- Secrets live in `.env` / `config.php`, which are git-ignored.

## Sharing a temporary demo

To let others try the app from your own PC, without deploying it:

```
cloudflared.exe tunnel --url http://localhost:80
```

Share the `https://<random>.trycloudflare.com/ai-savings/` link it prints. It stops working when you close the window. Do not leave a tunnel running unattended.

## Troubleshooting

| Problem | What to try |
|---|---|
| Blank page or database error | Check that MySQL is running and that `smartsave` was imported |
| "Could not connect" | Check `DB_*` values in `config.php` (password, port) |
| AI chat says no key | Check `.env` contains `GEMINI_API_KEY=...` with no extra spaces |
| AI chat HTTP 404 / model error | Update `GEMINI_MODEL` in `config.php` to a model Google currently offers |
| AI chat times out on Windows | Allow Apache (`httpd.exe`) outbound in your firewall or antivirus (e.g. McAfee) |
| Reply cut off | Type "continue", and the coach carries on |
| Styles look old | Hard refresh with **Ctrl + F5** |

## Limitations

- This is a student project, which is not audited for production use. Use HTTPS and a strong database password if host it publicly.
- Transactions are entered manually (no bank or e-wallet import).
- Single currency (MYR).
- AI output is guidance, **not financial advice**.

## Author
Gan Wei Jun - Final Year Project, Sunway University, Malaysia.
