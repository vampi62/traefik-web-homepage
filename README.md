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

Icons are searched in the background (several in parallel) and stored in `html/cache/` (this folder must be writable). When no icon is found, the search is not retried for 24 hours, except with the refresh button.

if your browser is in dark mode, the site will automatically switch to a dark theme.

![menu](https://github.com/vampi62/traefik-web-homepage/blob/main/menu.PNG)

The site also supports categorizing routers, allowing you to group routers by type. For example, you can group routers into categories like "Media," "Home Automation," or "Productivity." Each category is displayed as a panel containing its cards, with its own color and icon, making it easy to identify routers at a glance. Category icons are [Font Awesome](https://fontawesome.com/search?ic=free) classes (e.g. `fas fa-home`), loaded from cdnjs in `template/index.html` (replace that link with a local copy if the page must not depend on a CDN).

![menu](https://github.com/vampi62/traefik-web-homepage/blob/main/menuCat.PNG)

The refresh button in the top-right corner searches all service icons again.
The first time you access the site, icons appear progressively while they are being searched. After that, they are served from the cache.

**Note:** This application only supports routes of type `Host`, `ClientIP`, `PathPrefix`, and `Query`, without additional complex conditions. Examples of valid routes include:
- ``Host(`service1.yourDNS.net`)``
- ``Host(`yourDNS.net`) && PathPrefix(`/service1/`)``
- ``(Host(`example.com`) && QueryRegexp(`mobile`, `^(true|yes)$`) && ClientIP(`192.168.1.0/24`)) || (Host(`example.com`) && Path(`/products`))``
- ``(Host(`test.example.com`) && PathPrefix(`/dashboard/`)) || (Host(`test.example.com`) && PathPrefix(`/api/`))``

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

To run this project as a Docker container:

```bash
sudo docker run -d \
	--net traefikNetwork \  # Replace with your Traefik network
	--name webmenu \
	--restart unless-stopped \
	--read-only=true \
	--security-opt no-new-privileges \
	--cap-drop ALL \
	--tmpfs /var/run/apache2 \
	-l "traefik.enable=true" \
	-l "traefik.http.routers.webmenu.rule=Host(\`yourDNS.net\`)" \ # Replace with your DNS
	-l "traefik.http.routers.webmenu.entrypoints=websecure" \
	-l "traefik.http.routers.webmenu.tls.certresolver=myresolver" \
	-l "traefik.http.routers.webmenu.service=webmenu@docker" \
	-l "traefik.http.services.webmenu.loadbalancer.server.port=80" \
	-v ${PWD}/html:/var/www/html \
	php:8.5-apache
```

add to other network if needed:

```bash
sudo docker network connect otherNetwork webmenu \  # Replace with your other network
```


### Notes on Docker Configuration:
- `--net traefikNetwork`: Replace `traefikNetwork` with the name of your Traefik network. This is essential for Traefik to route requests correctly.
- Ensure that the container has access to the same network as Traefik and the hosted services to allow the application to access Traefik's API and retrieve favicons from different services.
- Replace `yourDNS.net` with the domain you intend to use to access this application.

After deployment, navigate to `http://yourDNS.net` to access your Traefik web homepage and see the dynamically updated list of routers available on your Traefik setup. 