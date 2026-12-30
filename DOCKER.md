# Run BookShelfAware in Docker

This runs two containers:

- `booklib`: the website (PHP + Apache), on port **8090**
- `booklib-db`: a MariaDB database. Its files are kept in the `db/` folder next to `docker-compose.yml`

You need Docker and Docker Compose. Check with `docker compose version`.

---

## 1. Get the files

```bash
git clone https://github.com/sukritpant/book-shelf-aware.git ~/docker/book-library
cd ~/docker/book-library
```

No Git? On GitHub click **Code › Download ZIP**, then unzip it into `~/docker/book-library`.

## 2. Settings

```bash
cp .env.example .env
sed -i "s/change-me-to-something-long/$(openssl rand -hex 16)/" .env
chmod 600 .env
```

This copies the example settings, puts a random database password in, and makes the file readable only by you. You never type this password yourself; the two containers use it to talk to each other.

Open `.env` in a text editor if you want to change:

- `TZ`: your time zone, for example `Europe/London` or `Asia/Kathmandu`.
- `SITE_NAME`: the name shown at the top of the site.
- `GOOGLE_BOOKS_API_KEY`: optional. Lookups work without it, but a free key makes Google Books more reliable (Google Cloud › enable *Books API* › create an API key).

## 3. Check port 8090 is free

```bash
ss -ltn | grep ':8090 ' || echo "8090 is free"
```

If something already uses 8090, change `"8090:80"` in `docker-compose.yml` to another port such as `"8091:80"`, and use that port everywhere below.

## 4. Start it

```bash
docker compose up -d --build
docker compose ps
```

`--build` builds the website image (a minute the first time) and `up -d` starts both containers in the background. After about 30 seconds `ps` should show both as `healthy`.

## 5. Create your login

Open **http://localhost:8090** on the server. The installer only asks for a username and password, because the database is already set up. Then log in.

From another device on your network, use `http://<server-ip>:8090`. `hostname -I` shows the server's IP address.

---

## Phones and https

Browsers only allow the camera on `https://` sites, or on `localhost`.

| Device | What works |
| --- | --- |
| **The server itself** at `http://localhost:8090` | A webcam works. A **USB barcode scanner** works best: click in the box on the Scan page and scan. |
| **Phone** at `http://<server-ip>:8090` | Searching, browsing and typing ISBNs work. **The camera does not**, because the address is plain http. |
| **Phone over https** (below) | Everything works, camera included, and you can install it as an app. |

### Tailscale (private to your devices)

1. Install Tailscale on the server and on your phone, and log in to both.
2. In the Tailscale admin console, under **DNS**, turn on **MagicDNS** and **HTTPS Certificates**.
3. On the server run `sudo tailscale serve --bg 8090`.
4. On your phone open `https://<machine-name>.<your-tailnet>.ts.net`.

### Cloudflare Tunnel (your own domain)

**If `cloudflared` runs directly on the server:** in Cloudflare Zero Trust › **Networks › Tunnels**, choose your tunnel › **Public Hostname › Add**. Enter a subdomain such as `books` and your domain, set Type to `HTTP` and URL to `localhost:8090`.

**If `cloudflared` runs in Docker:** let it reach the app by name.

1. Next to `docker-compose.yml`, create `docker-compose.override.yml`. Use your tunnel's network name; `docker network ls` lists the networks:

   ```yaml
   services:
     app:
       networks: [default, cloudflare-net]
   networks:
     cloudflare-net:
       external: true
   ```

2. Run `docker compose up -d`. Only the website joins that network; the database stays private.
3. In the public hostname, set Type to `HTTP` and URL to `booklib:80`.

The site has its own login, but adding a Cloudflare Access policy (Zero Trust › **Access › Applications**, allowing only your email) keeps the login page off the open internet.

---

## Everyday commands

Run these from `~/docker/book-library`.

| Task | Command |
| --- | --- |
| See if it's running | `docker compose ps` |
| See errors | `docker compose logs --tail 50 app` |
| Stop / start | `docker compose stop` / `docker compose start` |
| Update to the latest version | `git pull` then `docker compose up -d --build` (back up first) |
| Forgot the password | `docker compose exec app php tools/reset-password.php` |
| Back up the library | `docker compose exec db sh -c 'mariadb-dump -u booklib -p"$MARIADB_PASSWORD" booklib' > booklib-$(date +%F).sql` |
| Restore a backup | `docker compose exec -T db sh -c 'mariadb -u booklib -p"$MARIADB_PASSWORD" booklib' < booklib-YYYY-MM-DD.sql` |

The backup contains everything: books, locations, your login and your book photos. Keep a copy somewhere other than the server.

The containers restart on their own after a reboot (`restart: unless-stopped`). For monitoring (for example Uptime Kuma), check `http://<server-ip>:8090/login.php`.

---

## Moving to shared hosting later

1. Make a backup with the command above.
2. Follow the cPanel or DirectAdmin steps in [README.md](README.md). After creating the database, import the `.sql` file in **phpMyAdmin** (Import tab).
3. Run `install.php` with that database. It keeps your books, locations and photos, and only sets the login again.

---

## Troubleshooting

- **`docker compose up` says "Set DB_PASSWORD in the .env file":** step 2 was skipped, or `.env` isn't next to `docker-compose.yml`.
- **"port is already allocated":** something else uses 8090. Change the port (step 3).
- **Page says the database isn't reachable yet:** MariaDB is still starting. Wait 30 seconds and reload. If it continues, run `docker compose logs db`.
- **Books aren't found online:** test from the server with `curl -sI https://openlibrary.org | head -1`; it should say `200`. If Google Books stops answering, add `GOOGLE_BOOKS_API_KEY` to `.env` and run `docker compose up -d`.
- **Changed `.env` but nothing happened:** run `docker compose up -d`. The containers only read `.env` when they're (re)created.
- **Start completely fresh (deletes all books):** `docker compose down`, then `sudo rm -rf db`, then `docker compose up -d`.
