# AMCK Compound — Apartment Management System

## How to run (XAMPP, Windows)

1. Open XAMPP and start **Apache** and **MySQL**.
2. Copy the whole `AMCK-Compound` folder into `C:\xampp\htdocs\`.
3. Open http://localhost/phpmyadmin, click **Import**, choose `backend/config/schema.sql`, click **Go**. This creates the `amck_compound` database.
4. Open http://localhost/AMCK-Compound/frontend/index.html
5. Password: `amck123`

Do not open the pages by double-clicking them. They need Apache to reach the PHP backend.

## Using VS Code Live Server instead

Start Apache and MySQL in XAMPP and keep the folder in `C:\xampp\htdocs\AMCK-Compound`. Live Server on port 5500 then works too, because `frontend/assets/js/config.js` points to `http://localhost/AMCK-Compound/backend/api`.

## Settings

- Database user and password: `backend/config/db.php` (defaults `root` with no password, as in XAMPP). They can also be set with `AMCK_DB_USER` and `AMCK_DB_PASS`.
- Admin password: `AMCK_ADMIN_PASSWORD` environment variable, or edit the default in `backend/api/auth.php`.
- Backend address used by the front end: `frontend/assets/js/config.js`.
