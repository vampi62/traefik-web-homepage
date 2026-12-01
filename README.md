# Traefik Web Homepage

This project allows you to create a dynamic web page that lists the various routers available on Traefik.

The site retrieves information from Traefik via its API and displays it in a table format:
- If a service is down, it might not be displayed on the page.
- If a service has an IPWhitelist middleware, the site will check if the client's IP address is authorized to access the service; if not, the link will not be displayed.
- If you have configured a health check for your services, the link box will appear red if the service is down, making it easy to identify non-functional services.

For routers meeting the above conditions, a card with the service's name will be displayed, allowing users to access it. The site will load and display the icon (favicon) of each service within its card, if available; otherwise the card shows the service's initial.

## How favicons are found

The link is built from the Traefik rule, but the service behind it may redirect (`https://wireguard.example.com` → `/login`), live under a path prefix, check the `Host` header, or only declare its icon in a web manifest. For each router the favicon module:

1. loads the service page from the **backend server** reported by the Traefik API, sending the same headers as Traefik (`Host`, `X-Forwarded-*`), which bypasses authentication middlewares and IP allow lists; if that fails, it loads the **public URL** through Traefik itself (connecting to the host of `apiUrl` on the entrypoint port);
2. follows redirects (HTTP 3xx, `<meta refresh>`, simple JavaScript redirects). A redirect to the public URL is mapped back to the backend; a redirect to another domain (SSO portal…) is not followed, so the portal's icon is never used;
3. tries every candidate by preference: `<link rel="icon">` (SVG first, then the most suitable size), `apple-touch-icon`, web manifest icons, then `favicon.ico` / `favicon.svg` / `favicon.png`. A response is kept only if its content really is an image (SPAs often answer `index.html` for `/favicon.ico`).

Icons are searched in the background (several in parallel) and stored in the cache folder (`cacheDir`, `/var/cache/webmenu` by default). This folder is outside the web root, so the site itself can be mounted read-only; icons are served by `icon.php` with long-lived cache headers and a restrictive Content-Security-Policy. When no icon is found, the search is not retried for 24 hours, except with the refresh button. If the cache folder is not writable, a warning is displayed at the top of the page.

If your browser is in dark mode, the site will automatically switch to a dark theme.

A search field filters the cards by name or address (case and accent insensitive): press `/` to focus it, `Enter` to open the first result (`Ctrl`/`Cmd` + `Enter` for a new tab), `Esc` to clear it. The search can also be prefilled from the URL (`https://yourDNS.net/?q=grafana`), which allows adding the page as a custom search engine in the browser.

![menu](https://github.com/vampi62/traefik-web-homepage/blob/main/menu.PNG)

The site also supports categorizing routers, allowing you to group routers by type. For example, you can group routers into categories like "Media," "Home Automation," or "Productivity." Each category is displayed as a panel containing its cards, with its own color and icon, making it easy to identify routers at a glance. Category icons are [Font Awesome Free 6](https://fontawesome.com/search?ic=free) classes (e.g. `fas fa-home`), served locally from `html/vendor/fontawesome` (no CDN).

![menu](https://github.com/vampi62/traefik-web-homepage/blob/main/menuCat.PNG)

The refresh button in the top-right corner searches all service icons again.
The first time you access the site, icons appear progressively while they are being searched. After that, they are served from the cache.

### Supported rules

The link of each card is built from the router rule (Traefik v2 and v3 syntax, `&&` taking precedence over `||`, `!` negation, parentheses):

| Matcher | Effect on the link |
| --- | --- |
| `Host`, `HostSNI` | host of the link (first value) |
| `HostRegexp`, `HostSNIRegexp` | host when the regex is a literal (``^app\.example\.com$``); otherwise the router is not displayed |
| `Path`, `PathPrefix`, `PathRegexp` | path of the link (fixed part only for a regex or a v2 template) |
| `Query`, `QueryRegexp` | query string (first alternative of a simple regex such as `^(true\|yes)$`) |
| `ClientIP` | the alternative is kept only if the visitor's IP matches |
| `Method` | kept if `GET` is allowed |
| `Header`, `HeaderRegexp` | not satisfiable by a browser click: the alternative is ignored |

When several alternatives are possible (`||`), the first one that matches the visitor and gives a host is used. Examples:
- ``Host(`service1.yourDNS.net`)``
- ``Host(`yourDNS.net`) && PathPrefix(`/service1/`)``
- ``(Host(`example.com`) && QueryRegexp(`mobile`, `^(true|yes)$`) && ClientIP(`192.168.1.0/24`)) || (Host(`example.com`) && Path(`/products`))`` → `https://example.com?mobile=true` from the LAN, `https://example.com/products` otherwise
- ``HostRegexp(`^grafana\.example\.com$`) && !ClientIP(`10.0.0.0/8`)``

## Installation

### 1. Traefik Configuration

To enable Traefik's API, add the following configuration to your Traefik settings:

```yaml
api:
  insecure: true
```

### 2. Clone and Configure the Project

To set up the project:

```bash
git clone https://github.com/vampi62/traefik-web-homepage.git
cd traefik-web-homepage
```

In the `config.json` file, configure the following options:

```json
{
    "apiUrl": "http://traefik:8080/api/",
    "cacheDir": "/var/cache/webmenu",
    "trustedProxies": [
        "127.0.0.0/8",
        "10.0.0.0/8",
        "172.16.0.0/12",
        "192.168.0.0/16",
        "::1/128",
        "fc00::/7"
    ],
    "entryPointName": {
        "http": "web",
        "https": "websecure"
    },
    "http": {
        "exclude": {
            "provider": [
                "internal"
            ],
            "router": [
                "webmenu@docker",
                "electrostoreAPI@docker",
                "dsm-web@file",
                "file-web@file",
                "vpn-web@file",
                "mta-sts@docker",
                "api@internal",
                "acme-http-bypass@internal",
                "ak-outpost-traefik-router@docker",
                "dashboard@internal"
            ]
        },
        "ignoreMiddleware": [
            "copilotBearerAPIKEY@file"
        ]
    },
    "tcp": {
        "exclude": {
            "provider": [
            ],
            "router": [
                "mqtt@docker"
            ]
        },
        "ignoreMiddleware": [
        ]
    },
    "enableCategories": true,
    "categories": {
        "unclassified": {
            "name": "Unclassified",
            "color": "#000000",
            "icon": "fas fa-question",
            "showIfNoRouter": false
        },
        "categories": {
            "Domotique": {
                "color": "#FF0000",
                "icon": "fas fa-home",
                "showIfNoRouter": true,
                "routers": [
                    "http-jeedom@docker",
                    "http-rhasspy@docker"
                ]
            },
            "Download": {
                "color": "#FFA500",
                "icon": "fas fa-download",
                "showIfNoRouter": true,
                "routers": [
                    "http-transmission@file",
                    "http-jdownloader@file"
                ]
            },
            "ERP": {
                "color": "#FFFF00",
                "icon": "fas fa-building",
                "showIfNoRouter": true,
                "routers": [
                    "http-grocy@docker",
                    "http-mmp@docker",
                    "http-electrostoreFRONT@docker"
                ]
            },
            "NAS": {
                "color": "#00FF00",
                "icon": "fas fa-hdd",
                "showIfNoRouter": true,
                "routers": [
                    "tcp-dsm-websecure@file",
                    "tcp-file-websecure@file",
                    "tcp-vpn-websecure@file"
                ]
            },
            "IA": {
                "color": "#00FFFF",
                "icon": "fas fa-brain",
                "showIfNoRouter": true,
                "routers": [
                    "http-ai@file",
                    "http-sd-invoke@file",
                    "http-sd-forge@file",
                    "http-sd-a1111@file"
                ]
            }
        }
    },
    "debug": {
        "enabled": false,
        "router": "copilot@file"
    }
}
```

- **apiUrl**: This is the URL to access Traefik's API. If Traefik is running on a different host or port, update this URL accordingly.
- **cacheDir** (optional, default `/var/cache/webmenu`): folder where icons are stored. It must be writable by the web server user (`www-data`). A relative path starts from the `html` folder.
- **trustedProxies** (optional, default: private networks and loopback): proxies allowed to give the visitor's IP in `X-Forwarded-For`. The header is read from right to left and the first address that is not a trusted proxy is the visitor, so a value forged by the visitor is ignored. This IP is used for `ClientIP` rules and `ipAllowList` middlewares.
- **entryPointName**: This section specifies the entry points to use for HTTP and HTTPS routers. These names should match the entry points configured in Traefik.
- **http**: This section specifies the configuration for HTTP routers.
- **exclude**: This section specifies providers and routers to exclude from display. For example, excluding internal routers like `webmenu` keeps them hidden on the homepage.
- **ignoreMiddleware**: This section lists middlewares that, if used by a router, will cause that router to be excluded from the web page.
- **tcp**: This section specifies the configuration for TCP routers. The `exclude` and `ignoreMiddleware` options work similarly to their HTTP counterparts.
- **enableCategories**: This option enables or disables the display of categories on the homepage.
- **categories**: This section defines the categories and routers to display on the homepage.
  - **unclassified**: This section defines the settings for the unclassified category.
    - **name**: The name to use for routers that do not belong to any category.
    - **color**: The color to use for the unclassified category.
    - **icon**: The icon to use for the unclassified category.
    - **showIfNoRouter**: Whether to display the unclassified category if no routers are available.
  - **categories**: This section defines the categories to display on the homepage.
    - **Domotique**: This is an example category. You can add or remove categories as needed.
      - **color**: The color to use for this category.
      - **icon**: The icon to use for this category.
      - **showIfNoRouter**: Whether to display this category if no routers are available.
      - **description** (optional): A short text displayed under the category title.
      - **routers**: A list of routers that belong to this category, as `<type>-<router name>` (e.g. `http-jeedom@docker`, `tcp-dsm-websecure@file`).
- **debug**: This option enables or disables debug mode. When enabled, additional information will be displayed in the browser console.
  - **enabled**: Set this to `true` to enable debug mode.
  - **router**: The router to debug (e.g. `jeedom@docker`): its middleware checks and every request made by the favicon search are written to the PHP error log (`docker logs webmenu`).

## Docker Deployment

The container runs with a read-only file system, no capabilities, and the site mounted read-only; only the icon cache is writable, in a volume outside the web root.

### Docker Compose

A complete example is provided in [docker/docker-compose.yml](docker/docker-compose.yml): copy the `html` folder to `/opt/webmenu/site`, the `docker` folder to `/opt/webmenu/docker`, replace `example.com` with your domain, then:

```bash
docker compose -f /opt/webmenu/docker/docker-compose.yml up -d
```

### Docker run

```bash
# once: create the cache volume and give it to www-data (uid 33)
sudo docker volume create webmenu_cache
sudo docker run --rm -v webmenu_cache:/var/cache/webmenu --entrypoint chown php:8.5-apache -R 33:33 /var/cache/webmenu

sudo docker run -d \
	--net traefikNetwork \
	--name webmenu \
	--restart unless-stopped \
	--user 33:33 \
	--read-only=true \
	--security-opt no-new-privileges \
	--cap-drop ALL \
	--tmpfs /var/run/apache2 \
	-l "traefik.enable=true" \
	-l "traefik.http.routers.webmenu.rule=Host(\`yourDNS.net\`)" \
	-l "traefik.http.routers.webmenu.entrypoints=websecure" \
	-l "traefik.http.routers.webmenu.tls.certresolver=myresolver" \
	-l "traefik.http.routers.webmenu.service=webmenu@docker" \
	-l "traefik.http.services.webmenu.loadbalancer.server.port=80" \
	-v ${PWD}/html:/var/www/html:ro \
	-v ${PWD}/docker/remoteip.conf:/etc/apache2/conf-enabled/remoteip.conf:ro \
	-v webmenu_cache:/var/cache/webmenu \
	php:8.5-apache
```

Replace `traefikNetwork` with the name of your Traefik network and `yourDNS.net` with your domain. Add the container to other networks if needed:

```bash
sudo docker network connect otherNetwork webmenu
```

### Notes on Docker Configuration

- **Network**: the container must reach Traefik's API and the hosted services (same networks as Traefik) to retrieve the favicons.
- **`user: 33:33`**: with `cap_drop: ALL`, Apache started as root cannot switch to `www-data` (`setgid: unable to set group id to Group 33` in the logs) and its workers keep running as root. Starting it directly as `www-data` avoids this; Docker allows binding port 80 without privileges.
- **Cache volume**: a new volume belongs to root; it must be given to `www-data` once (the `webmenu-cache-init` service of the compose example does it at each start). Do not mount it inside the site folder: the cache lives in `/var/cache/webmenu` (`cacheDir`).
- **Client IP**: [docker/remoteip.conf](docker/remoteip.conf) enables `mod_remoteip` so that Apache logs the visitor's IP sent by Traefik in `X-Forwarded-For` instead of Traefik's IP. Adjust `RemoteIPInternalProxy` if Traefik is not on a private network.
- **Protected files**: `config.json` and the `class` folder are not reachable from the web (`.htaccess`, enabled by `AllowOverride All` in the `php:apache` image).

After deployment, navigate to `https://yourDNS.net` to access your Traefik web homepage and see the dynamically updated list of routers available on your Traefik setup.