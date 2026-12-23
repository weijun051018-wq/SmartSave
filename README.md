# SmartSave – AI-powered savings system (PHP + Apache + MySQL)

## Install (XAMPP / WAMP / Linux Apache)
1. Copy the `ai-savings` folder into Apache's web root (e.g. `C:\xampp\htdocs\ai-savings` or `/var/www/html/ai-savings`).
2. In the XAMPP Control Panel, start both **Apache** and **MySQL**.
3. Create the database:
   - Open **http://localhost/phpmyadmin**
   - Click **Import** → **Choose File** → select `data/schema.sql` → **Go**
   - This creates the `smartsave` database and its `users`, `transactions` and `goals` tables.
4. Check `config.php` — the defaults (`DB_HOST=127.0.0.1`, `DB_USER=root`, `DB_PASS=''`, `DB_NAME=smartsave`) match a default XAMPP install, so you shouldn't need to change anything. If your MySQL has a root password or runs on another port, edit those constants.
5. Open http://localhost/ai-savings/ and register an account.

Optional: `mod_headers` and `AllowOverride All` let the included `.htaccess` files apply.

## AI features
- Month-end spending forecast (run-rate blended with history)
- Anomaly detection (z-score per category)
- Category trend analysis, 50/30/20 check, goal projections, 0-100 health score
- "Ask the AI coach" chat: get a free API key at https://aistudio.google.com/apikey and paste it into `GEMINI_API_KEY` in `config.php` (or set it as a server environment variable). Without a key, the rest of the site still works — only the chat is disabled.

## Files
config.php (app + DB settings) · includes/bootstrap.php (MySQL connection, sessions, CSRF) · includes/ai.php (analysis engine)
data/schema.sql (import this to create the database) · index, register, login, logout, dashboard, transactions, goals, insights .php · assets/style.css

## Switching environments
Database settings read from environment variables first (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`), falling back to the XAMPP defaults in `config.php`. On a different host (e.g. a Linux server or shared hosting), either set those environment variables or edit the `define()` lines directly.

## Security notes
- Keep your Gemini key in `.env` (or a server environment variable). `.htaccess` blocks web access to `.env`; if possible move it above the web root.
- Login attempts and AI-chat usage are rate-limited using the `rate_events` table (created automatically; also included in `data/schema.sql`).
- Chart.js is bundled in `assets/` (no CDN needed). Turn on HTTPS in production; the session cookie becomes `Secure` automatically.
