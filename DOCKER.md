# Run BookShelfAware in Docker on your Linux Mint PC

This runs two containers, the same way as Jellyfin and Immich in the home server guide:

- `booklib`: the website (PHP + Apache), on port **8090**
- `booklib-db`: a MariaDB database. Its files are kept in `~/docker/book-library/db`

Docker and Docker Compose are already installed if you followed the home server guide. Check with `docker compose version`.

---

## 1. Put the files in place

Download `home-book-library.zip` to your Downloads folder, then:

```bash
mkdir -p ~/docker/book-library && cd ~/docker/book-library
unzip ~/Downloads/home-book-library.zip
```
Makes the folder and unpacks the app into it. You should see `docker-compose.yml`, `Dockerfile`, `index.php` and so on when you run `ls`.

## 2. Set a database password

```bash
cp .env.example .env
sed -i "s/change-me-to-something-long/$(openssl rand -hex 16)/" .env
cat .env
```
Copies the example settings and puts a random password in. You never type this password yourself; the two containers use it to talk to each other. If you're not in Nepal, change `TZ` in `.env` (for example `TZ=Europe/London`).

## 3. Check port 8090 is free

```bash
ss -ltn | grep ':8090 ' || echo "8090 is free"
```
If something is already using 8090, open `docker-compose.yml` and change `"8090:80"` to another port such as `"8091:80"`. Use that port everywhere below.

## 4. Start it

```bash
docker compose up -d --build
docker compose ps
```
`--build` builds the website image from the files in this folder (takes a minute the first time). `up -d` starts both containers in the background. After about 30 seconds `ps` should show both as `healthy`.

## 5. Create your login

Open **http://localhost:8090** on the PC. It goes to the installer, which only asks for a username and password, because the database is already set up. Then log in.

From another device on your home network use `http://<pc-ip>:8090`. `hostname -I` shows the PC's IP address.

---

## Scanning: camera, phone, USB scanner

Browsers only allow the camera on `https://` sites, or on `localhost`.

| Device | What works |
| --- | --- |
| **The PC itself** at `http://localhost:8090` | A webcam works. A **USB barcode scanner** works best: click in the box on the Scan page and scan. |
| **Phone** at `http://<pc-ip>:8090` | Searching, browsing, and typing ISBNs all work. **The camera does not**, because the address is plain http. |
| **Phone over https** (see next section) | Everything works, camera included. |

### Get https for your phone with your Cloudflare tunnel

You already have a Cloudflare tunnel from the home server guide. Add the library to it the same way as Immich:

1. In the Cloudflare dashboard go to **Zero Trust › Networks › Tunnels**, choose your tunnel, then **Public Hostname › Add a public hostname**.
2. Subdomain `books`, your domain, Type `HTTP`, URL `localhost:8090`. (If `cloudflared` runs in Docker, use `<pc-ip>:8090` instead.)
3. Save, then open `https://books.<yourdomain>` on your phone, log in, go to **Scan**, and **Add to Home Screen**.

The site has its own login, so it's safe to put online. For extra protection you can also put a Cloudflare Access policy in front of it.

---

## Everyday commands

Run these from `~/docker/book-library`.

| Task | Command |
| --- | --- |
| See if it's running | `docker compose ps` |
| See errors | `docker compose logs --tail 50 app` |
| Stop / start | `docker compose stop` / `docker compose start` |
| Update after I send you new files | unzip the new files over the old ones, then `docker compose up -d --build` |
| Forgot the password | `docker compose exec app php tools/reset-password.php` |
| Back up the library | `docker compose exec db sh -c 'mariadb-dump -u booklib -p"$MARIADB_PASSWORD" booklib' > booklib-$(date +%F).sql` |
| Restore a backup | `docker compose exec -T db sh -c 'mariadb -u booklib -p"$MARIADB_PASSWORD" booklib' < booklib-YYYY-MM-DD.sql` |

The containers restart on their own after a reboot (`restart: unless-stopped`).

**Add it to Uptime Kuma:** a new HTTP monitor for `http://<pc-ip>:8090/login.php`.

---

## Moving to your DirectAdmin server later

1. Make a backup with the command above.
2. Follow the DirectAdmin steps in `README.md`. After creating the database, import the `.sql` file in DirectAdmin's **phpMyAdmin** (Import tab).
3. Run `install.php` with that database. It keeps your books and locations and only sets the login again.

---

## Troubleshooting

- **`docker compose up` says "Set DB_PASSWORD in the .env file":** step 2 was skipped, or `.env` is in the wrong folder. It must sit next to `docker-compose.yml`.
- **"port is already allocated":** something else uses 8090. Change the port (step 3).
- **Page says the database isn't reachable yet:** MariaDB is still starting. Wait 30 seconds and reload. If it continues, run `docker compose logs db`.
- **Books aren't found online:** test from the PC with `curl -sI https://openlibrary.org | head -1`. It should say `200`. If Google Books stops answering, add a free API key to `GOOGLE_BOOKS_API_KEY` in `.env` and run `docker compose up -d`.
- **Start completely fresh (deletes all books):** `docker compose down`, then `sudo rm -rf db`, then `docker compose up -d`.
