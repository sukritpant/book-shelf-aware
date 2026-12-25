# BookShelfAware

A small self-hosted website for keeping track of the books in your home and where each one is stored.

- **Locations:** set up places, rooms, shelves, boxes (or anything else), nested as deep as you like. For example *Home › Study › Bookcase 2 › Top shelf*.
- **Scan:** use your phone's camera, a USB or Bluetooth barcode scanner, or type an ISBN.
  - A **new** book is looked up online (Open Library, then Google Books) and you choose where to store it.
  - A book you **already have** shows where it belongs, in big letters, with buttons to move it or remove it.
- **Search** by title, author, ISBN or barcode, and filter by location (a room includes everything inside it).
- **Add, edit, move and remove** books, including books without a barcode.
- **Export** any search to CSV (opens in Excel or LibreOffice).
- **Single user** with a password login. Runs on plain PHP + MySQL, so it works on DirectAdmin shared hosting, or on a machine at home.

---

## Requirements

- PHP 8.0 or newer with `pdo_mysql` (or `pdo_sqlite`), `curl` and `mbstring`. Almost every DirectAdmin host has these on.
- A MySQL or MariaDB database (or SQLite, which needs nothing extra).
- **HTTPS.** Phone browsers only allow the camera on `https://` sites. DirectAdmin gives you free certificates through Let's Encrypt.

---

## Install on DirectAdmin

### 1. Make a home for it

Pick one:

- **A subdomain (recommended)**, such as `books.yourdomain.com`: in DirectAdmin go to **Account Manager › Subdomain Management**, add `books`. Its files live in `domains/yourdomain.com/public_html/books/`.
- **A folder** of your main site, such as `yourdomain.com/books`: you'll just create a `books` folder inside `public_html` in step 4.

### 2. Turn on HTTPS

**Account Manager › SSL Certificates** → choose *Get automatic certificate from ACME provider (Let's Encrypt)*, tick your domain and the `books.` subdomain, and save. Wait a minute, then check that `https://books.yourdomain.com` loads.

Then turn on **Force SSL with https redirect** in **Domain Setup** for that domain if your DirectAdmin shows the option. (Or uncomment the three `Rewrite` lines at the bottom of `.htaccess`.)

### 3. Create the database

**Account Manager › MySQL Management › Create new Database**.

- Database name: `books` (DirectAdmin adds your username in front, so it becomes something like `myuser_books`).
- Database user: `books` (becomes `myuser_books`).
- Let it generate a password and **copy it somewhere**. You need the full names with the prefix and the password in step 5.

### 4. Upload the files

1. Open **System Info & Files › File Manager** and go to the folder from step 1.
2. Upload `home-book-library.zip`, then click it and choose **Extract**.
3. Make sure `index.php`, `install.php`, `inc/`, `assets/` and `data/` are **directly** in that folder (not inside an extra `book-library/` folder). If they ended up one level too deep, move them up.

### 5. Run the installer

Open `https://books.yourdomain.com/install.php` and fill in:

- **Database:** MySQL, host `localhost`, port `3306`, plus the name, user and password from step 3.
- **Your login:** a username and a password of at least 8 characters.

Click **Install**. When you see *All set*, delete `install.php` in the File Manager (it already locks itself, this is just tidy).

> Run the installer straight after uploading. Until it has run, anyone who finds the page could set up the login.

### 6. Start using it

1. Log in and open **Locations**. Add your home, then rooms inside it, then shelves and boxes inside those.
2. On your phone, open the site and go to **Scan**. In your browser's menu choose **Add to Home Screen** so it opens like an app.
3. Tap **Use camera**, allow camera access, and point it at the barcode on the back of a book.

---

## How scanning works

- **New books go to:** the location at the top of the Scan page. It remembers your last choice, so when you're filling *Box 12* you set it once and scan away.
- **+ New location:** creates a box or shelf right from the Scan page without leaving it.
- **Keep scanning after each book:** the camera stays on and waits for the next barcode.
- **Quick add:** books found online are saved straight away to the chosen location, with no extra tap. Good for packing boxes. Books that aren't found online still ask you for a title.
- **A book you already have** shows *Belongs in: Home › Study › Shelf 2*. From there you can **Move** it, **Remove from library**, or **Add another copy**.
- **USB or Bluetooth barcode scanners** act like a keyboard. Click in the box at the top of the Scan page and scan; the scanner types the number and presses Enter for you. Works on a laptop or desktop with no camera needed.
- **Books with no barcode** (old books, notebooks): type anything into the box, or use **➕ Add** in the menu, and type the details yourself. You can also print your own barcode labels and stick them on: any barcode text works as an ID.

---

## Everyday tasks

| I want to… | Do this |
| --- | --- |
| Find where a book is | Type part of the title, author or ISBN in the search box on the home page, or scan it on the Scan page. |
| See everything in a box | **Locations** → click the box's name. A room shows everything in all its shelves and boxes. |
| Move a whole box to another room | **Locations** → *edit* on the box → change **Inside**. All its books move with it. |
| Delete a location | **Locations** → *edit* → **Delete location**. Books and locations inside it move up one level, nothing is deleted. |
| Back up | DirectAdmin **MySQL Management** → your database → **Download/Backup**. For a readable copy, **Books** → **Download as CSV**. |
| Change my password, or I forgot it | Delete `config.php` in the File Manager, upload `install.php` again and re-run it with the same database details. Your books and locations are kept; only the login is replaced. Delete `install.php` afterwards. |

---

## Running it at home instead (Linux Mint)

**With Docker (recommended):** see [DOCKER.md](DOCKER.md). It runs the app and a MariaDB database in two containers on port 8090.

**Without Docker**, for a quick try:

```bash
sudo apt install php-cli php-sqlite3 php-curl php-mbstring
cd ~/book-library          # the unzipped folder
php -S 0.0.0.0:8080
```

Then open `http://localhost:8080/install.php`, choose **SQLite**, and set your login. The library is stored in `data/library.sqlite`.

The camera only works on `https://` (or on `localhost` on the same computer). To scan with a phone at home, put it behind HTTPS, for example with the Cloudflare tunnel from the home server guide, or use a USB scanner on the computer itself.

---

## Troubleshooting

- **"Use camera" says it only works over https:** open the site with `https://`. If the certificate isn't there yet, redo step 2.
- **Camera opens but nothing scans:** hold the book 15–25 cm away, in good light, with the barcode filling most of the white frame. On iPhones, use Safari. If it still won't read, type the ISBN printed above the barcode.
- **Book not found online:** Open Library and Google Books don't know every book, especially older or non-English ones. Type the title yourself; it's saved all the same.
  Google Books also limits lookups without a key. If books stop being found, create a free API key in Google Cloud (enable *Books API*) and paste it into `google_books_api_key` in `config.php`.
- **White page or "500 Internal Server Error":** in DirectAdmin check that the PHP version is 8.0 or newer. Look at the error log under **System Info & Files › Site Summary / Statistics / Logs**.
- **Installer says data/ isn't writable** (SQLite only): in the File Manager set `data/` permissions to `755`.

---

## What's in the folder

```
index.php       Home: search, totals, recent books
scan.php        Scan page (camera, USB scanner, typing)
books.php       Search and list, CSV export
book.php        One book: view, edit, remove; also "Add a book"
locations.php   Places, rooms, shelves, boxes
api.php         JSON endpoints used by the Scan page
login.php, logout.php, install.php
inc/            PHP code (blocked from the web by .htaccess)
assets/         CSS, scan.js, and the ZXing barcode reader (Apache 2.0 licence)
data/           SQLite file, if you chose SQLite (blocked from the web)
config.php      Created by the installer (blocked from the web)
```

Security: passwords are stored as bcrypt hashes, every form and API call has a CSRF token, all database queries are parameterised, and pages are marked `noindex` so search engines skip them.

---

## Next steps (ideas)

- **Several people / households:** add a `user_id` or `library_id` column to `books` and `locations`, a sign-up page, and filter every query by it. The `users` table is already there.
- Print QR labels for boxes, so scanning a box shows what's in it.
- Borrowed / lent-out status, reading status, tags.
- Book cover photos taken with the phone for books not found online.

## Credits
- Barcode reading: ZXing (https://github.com/zxing-js/library), assets/vendor/zxing.min.js, Apache License 2.0.
- Typeface: Epilogue (https://github.com/Etcetera-Type-Co/Epilogue), assets/fonts/, SIL Open Font License 1.1, see assets/fonts/OFL.txt.
- Look: designed with the Hallmark design skill (https://github.com/Nutlope/hallmark), Ink theme.
- Book details: Open Library (https://openlibrary.org) and Google Books (https://books.google.com).
