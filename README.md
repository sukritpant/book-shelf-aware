# BookShelfAware

A small self-hosted web app for keeping track of the books in your home and where each one is stored. Scan a barcode with your phone and it tells you which room, shelf or box the book belongs in.

It's written in plain PHP with MySQL/MariaDB (or SQLite). It runs on a computer at home in Docker, and also on ordinary cPanel or DirectAdmin web hosting with no special setup.

## Features

- **Locations:** places, rooms, shelves and boxes (or anything else), nested as deep as you like. For example *Home › Study › Bookcase 2 › Top shelf*.
- **Scan:** use your phone's camera (it opens full screen), a USB or Bluetooth barcode scanner, or type an ISBN.
  - A **book you already have** shows where it belongs, in big letters, with buttons to move or remove it.
  - A **new book** is looked up first in your own library and in books you've scanned before, then online (Open Library, then Google Books). You choose where to store it.
- **Books without an ISBN** (old books, local prints): add them by hand and take a photo of the cover and of the title page or author details.
- **Not found online?** The form asks for the details Open Library needs (publisher, year, place, language, format, pages, a note on the author) plus a cover photo. These books are tagged **For Open Library** so you can contribute them later.
- **Search** by title, author, ISBN or barcode, with suggestions as you type. Filter by location (a room includes everything inside it).
- **Move many books at once:** tick books on the Books page, or move every book in a shelf or box, to another location.
- **Export** any search to CSV (opens in Excel or LibreOffice).
- **Installable app (PWA):** add it to your phone's home screen and it opens like an app.
- **Optional Google Books API key** for more reliable lookups (`GOOGLE_BOOKS_API_KEY` in `.env` for Docker, or `google_books_api_key` in `config.php` on hosting).
- **Single user** with a password login. Your data stays on your own machine or hosting account.

---

## Option 1: Self-host at home with Docker (recommended)

This is the easiest way to run it on a home server, a spare PC or a Raspberry Pi-class machine. It starts two containers: the website (PHP + Apache) and a MariaDB database.

### What you need

- Linux (or macOS/Windows) with **Docker** and **Docker Compose**. Check with `docker compose version`.
- About 100 MB of memory while running.

### Install

```bash
git clone https://github.com/sukritpant/book-shelf-aware.git ~/docker/book-library
cd ~/docker/book-library
cp .env.example .env
sed -i "s/change-me-to-something-long/$(openssl rand -hex 16)/" .env
docker compose up -d --build
```

- `.env` holds the database password (random, you never type it), your time zone (`TZ`, e.g. `Europe/London`) and an optional Google Books API key. Keep it private.
- The app listens on port **8090**. If that port is taken, change `"8090:80"` in `docker-compose.yml`.
- After about 30 seconds, `docker compose ps` should show both containers as `healthy`.

Open **http://localhost:8090**. The first visit asks you to choose a username and password; the database is already set up. Your library is stored in the `db/` folder next to `docker-compose.yml`.

More detail (backups, restore, password reset, troubleshooting) is in [DOCKER.md](DOCKER.md).

### Use it from your phone: you need https

Phone browsers only allow the camera on `https://` addresses (or `localhost`). Searching and typing ISBNs work over plain `http://<pc-ip>:8090`, but for scanning with the camera pick one of these:

- **Tailscale** (private, nothing exposed to the internet): install Tailscale on the server and your phone, enable HTTPS certificates in the Tailscale admin console, then on the server run `sudo tailscale serve --bg 8090`. Open `https://<machine-name>.<your-tailnet>.ts.net` on your phone.
- **Cloudflare Tunnel** (your own domain, reachable anywhere): in Cloudflare Zero Trust › Networks › Tunnels, add a public hostname such as `books.example.com`. If `cloudflared` runs directly on the server, point it to `http://localhost:8090`. If it runs in Docker, put the app on the tunnel's Docker network (see [DOCKER.md](DOCKER.md)) and use `http://booklib:80`. Adding a Cloudflare Access policy (email login) in front of it is recommended.
- **A reverse proxy** you already run (Caddy, Nginx Proxy Manager, Traefik) pointing to port 8090.

Then open the https address on your phone, log in, and choose **Install** or **Add to Home Screen**.

### Back up

Everything (books, locations, photos) is in the database. Photos are stored in it too, so one dump covers everything:

```bash
cd ~/docker/book-library
docker compose exec db sh -c 'mariadb-dump -u booklib -p"$MARIADB_PASSWORD" booklib' > booklib-$(date +%F).sql
```

Keep that file somewhere else (another disk, cloud storage). Copying the `db/` folder while the containers are stopped also works.

### Update

```bash
cd ~/docker/book-library
git pull
docker compose up -d --build
```

Your books are kept; the database is upgraded automatically on the first page load. Make a backup first (see DOCKER.md).

---

## Why PHP?

Plain PHP and MySQL run on almost any cheap shared hosting plan, with no Docker, Node or command line needed. So the same app you run at home can also live on a hosting account you already pay for, with https and backups handled by the host, and you can scan from anywhere.

## Option 2: Shared web hosting (cPanel or DirectAdmin)

### What you need

- PHP **8.0 or newer** with `pdo_mysql` (or `pdo_sqlite`), `curl` and `mbstring`. These are on by default almost everywhere.
- One MySQL/MariaDB database.
- **https** on the domain (free Let's Encrypt certificates on both panels).

### Steps

| Step | cPanel | DirectAdmin |
| --- | --- | --- |
| **1. Pick an address.** A subdomain such as `books.example.com` is tidiest. | **Domains** (or **Subdomains**) › create `books` | **Account Manager › Subdomain Management** › add `books` |
| **2. Turn on https** | **SSL/TLS Status** › run **AutoSSL** for the subdomain | **SSL Certificates** › *Get automatic certificate (Let's Encrypt)*, tick the subdomain. Optionally turn on **Force SSL** |
| **3. Choose PHP 8.x** with `pdo_mysql`, `curl` and `mbstring` ticked | **Select PHP Version** (or **MultiPHP Manager**) | **Domain Setup › PHP version** (or **PHP Version Selector**) |
| **4. Create the database.** Copy the full database name, user and password; the panel adds your account name in front, e.g. `myuser_books`. | **MySQL Database Wizard** › create the database and a user, and give the user **All Privileges** | **MySQL Management › Create new Database** |
| **5. Upload the files** | **File Manager** › open the subdomain's folder › **Upload** the ZIP › **Extract** | **File Manager** › open the subdomain's folder › **Upload** the ZIP › **Extract** |

To get the ZIP, on GitHub click **Code › Download ZIP**. After extracting, `index.php`, `install.php`, `inc/`, `assets/` and `data/` must sit **directly** in the subdomain's folder. If they end up inside an extra folder such as `book-shelf-aware-main/`, move them up one level. The Docker files (`Dockerfile`, `docker-compose.yml`) aren't needed and are blocked from the web.

**6. Run the installer straight away.** Open `https://books.example.com/install.php` and enter:

- **Database:** MySQL, host `localhost`, port `3306`, and the name, user and password from step 4.
- **Your login:** a username and a password of at least 8 characters.

When it says *All set*, delete `install.php` in the File Manager. It already locks itself, but this is tidier. Until the installer has run, anyone who finds the page could set up the login, so don't leave it waiting.

**7. Start using it.** Log in, open **Locations** and add your rooms, shelves and boxes. On your phone, open the site and choose **Add to Home Screen**.

### Hosting notes

- **Settings** are saved in `config.php`, which the installer creates and which is blocked from the web. To use a Google Books API key, put it in `google_books_api_key` there.
- **Photo uploads:** photos are shrunk in the browser (about 1600 px) before uploading, but if a phone can't shrink one, the original goes up. Raise `upload_max_filesize` to at least `10M` (and `post_max_size` to `24M`): cPanel › **MultiPHP INI Editor**, or DirectAdmin › **PHP settings** / **PHP Version Selector › Options**. Photos are stored in the database, so a database backup includes them.
- **Backups:** cPanel › **Backup** (download a MySQL database backup), or DirectAdmin › **MySQL Management** › your database › **Download**. For a readable copy, use **Books › Download as CSV**.
- **Forgot the password:** delete `config.php`, upload `install.php` again and run it with the same database details. Your books and locations are kept; only the login is replaced. If your host gives you SSH, `php tools/reset-password.php` does the same thing.
- **Updating:** download the new ZIP and upload it over the old files. Keep your `config.php`, and don't upload `install.php` unless you need it. The database upgrades itself on the next page load.
- **Moving from home to hosting** (or back): export the database (`mariadb-dump`, or phpMyAdmin › Export), import it in the other place's phpMyAdmin, then run `install.php` there to set the login.

---

## Option 3: A quick try with no database server

On any computer with PHP:

```bash
sudo apt install php-cli php-sqlite3 php-curl php-mbstring   # Debian, Ubuntu, Linux Mint
cd book-shelf-aware
php -S 0.0.0.0:8080
```

Open `http://localhost:8080/install.php`, choose **SQLite** and set your login. Everything is stored in `data/library.sqlite`. This is fine for trying it out on one computer. Use Option 1 or 2 for everyday use.

---

## How scanning works

- **New books go to** the location chosen at the top of the Scan page. It remembers your choice, so when you're filling *Box 12* you set it once and scan away. **+ New location** creates a box or shelf without leaving the page.
- **Keep scanning** leaves the camera on for the next barcode. **Quick add** saves books found online straight to the chosen location with no extra tap, which is handy when packing boxes.
- **USB or Bluetooth scanners** act like a keyboard: click in the box at the top of the Scan page and scan.
- **Books with no barcode:** use **Add** in the menu and type the details. You can also print your own barcode labels: any barcode text works as an ID.

## Everyday tasks

| I want to… | Do this |
| --- | --- |
| Find where a book is | Search on the home page, or scan it on the Scan page. |
| See everything in a box | **Locations** › click the box. A room shows everything on all its shelves and in all its boxes. |
| Move some books to another shelf | **Books** › tick the books › choose the new place in the bar at the bottom › **Move**. |
| Empty a box onto a shelf | **Books** › filter by the box › **Select all** (or *All N matching books*) › **Move**. |
| Move a whole box to another room | **Locations** › *edit* on the box › change **Inside**. Its books move with it. |
| See books to add to Open Library | **Books** › *N for Open Library*. |
| Delete a location | **Locations** › *edit* › **Delete location**. Books and locations inside it move up one level; nothing is deleted. |

## Troubleshooting

- **"Use camera" says it needs https:** open the site with `https://` (see the https options above).
- **Camera opens but nothing scans:** hold the book 15–25 cm away in good light, with the barcode filling most of the frame. On iPhone, use Safari. Otherwise type the ISBN printed above the barcode.
- **Book not found online:** Open Library and Google Books don't know every book, especially older and non-English ones. Type the details in; the book is tagged *For Open Library*. If many lookups fail, add a free Google Books API key (Google Cloud › enable *Books API* › create an API key) in `.env` (Docker) or `config.php` (hosting).
- **White page or "500 Internal Server Error" on hosting:** check that the PHP version is 8.0 or newer, then look at the error log in your control panel.
- **Installer says `data/` isn't writable** (SQLite only): set the `data/` folder's permissions to `755`.

## What's in the folder

```
index.php        Home: search, totals, recent books
scan.php         Scan page (camera, USB scanner, typing)
books.php        Search, list, bulk move, CSV export
book.php         One book: view, edit, photos, remove; also "Add a book"
locations.php    Places, rooms, shelves, boxes
photo.php        Serves book photos (login required)
api.php          JSON endpoints used by the Scan page
login.php, logout.php, install.php
inc/             PHP code (blocked from the web)
assets/          CSS, JavaScript, fonts, icons, the ZXing barcode reader
data/            SQLite file, if you chose SQLite (blocked from the web)
tools/           Command-line helpers (password reset)
Dockerfile, docker-compose.yml, .env.example, DOCKER.md   Docker setup
TODO.md          Planned work
```

**Security:** passwords are stored as bcrypt hashes. Every form and API call has a CSRF token, all database queries are parameterised, photos are only served to the logged-in user, and pages are marked `noindex`. Keep `.env` and `config.php` private; they're excluded from Git and blocked from the web.

## Feature requests and feedback

Ideas, bugs or questions are welcome:

- Open an issue on GitHub: https://github.com/sukritpant/book-shelf-aware/issues
- Or email **bookshelfaware@sukritpant.com**

Planned work is listed in [TODO.md](TODO.md).

## Credits

- Barcode reading: ZXing (https://github.com/zxing-js/library), `assets/vendor/zxing.min.js`, Apache License 2.0.
- Typeface: Epilogue (https://github.com/Etcetera-Type-Co/Epilogue), `assets/fonts/`, SIL Open Font License 1.1, see `assets/fonts/OFL.txt`.
- Look: designed with the Hallmark design skill (https://github.com/Nutlope/hallmark), Ink theme.
- Book details: Open Library (https://openlibrary.org) and Google Books (https://books.google.com).

## License

MIT. See [LICENSE](LICENSE).
