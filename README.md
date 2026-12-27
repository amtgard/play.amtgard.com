# Play Amtgard!

A simple web tool to help users find Amtgard parks and events near them or a specific location. It utilizes the ORK (Online Record Keeper) API to fetch and display data.

## Features

-   **Find Parks**: Search for Amtgard parks within a 100-mile radius of a location or your current position.
-   **Nearest Park**: Highlights the closest park above the results when one is within 20 miles, even if its next meeting is more than a week away.
-   **Find Events**: (Currently commented out in code) Search for events within a 500-mile radius.
-   **Geolocation**: Uses browser geolocation or manual address entry ("Look Near").
-   **Responsive Design**: Built with Materialize CSS for mobile compatibility.

## Developer Guide

### Prerequisites

-   [Docker](https://docs.docker.com/get-docker/)
-   [Docker Compose](https://docs.docker.com/compose/install/)

### Getting Started

1.  **Clone the repository** (if you haven't already).
2.  **Start the development server**:

    Run the following command in the project root:

    ```bash
    docker compose up
    ```

    To run in detached mode (background):

    ```bash
    docker compose up -d
    ```

3.  **Access the application**:

    Open your browser and navigate to:

    [http://localhost:48080](http://localhost:48080)

4.  **Stopping the server**:

    Press `Ctrl+C` if running in the foreground, or run:

    ```bash
    docker compose down
    ```

### Search Counts

`index.php` counts searches and clicks for the ORK's **Park Search Activity** report (ORK admins only). It posts each one to `ork-proxy.php`, which checks it and forwards it to the ORK's `PlayStats/Record`:

| `step` | When | Sent with it |
|---|---|---|
| `started` | A search starts | `method`: `geolocation` (asked when the page opens, or with the location button), `link` (place in the URL) or `typed` |
| `success`, `no_results`, `place_not_found`, `location_denied`, `location_unavailable`, `error` | A search ends | `method`; for `no_results` only (no parks in the list or the nearest park box), the location rounded to 0.1 degree |
| `clicked` | The first park opened from a search | `method` |
| `park_click` | Every park opened | `park` (its ORK id), and `click`: `park_page`, `kingdom_page`, `directions` or `map_pin` |

The ORK keeps daily totals only. Typed text is never sent.

### Project Structure

-   `index.php`: The main application logic and view.
-   `phoenix.webp`: Header art, cut out from the ORK's `clippy_large.png`. `index.php` embeds it in the page, because the host nginx treats every path except `/ork-proxy.php` as a place to search. New files must also be added to the `COPY` line in `docker/Dockerfile.prod`.
-   `content.html`: (Appears to be a static content file, usage to be confirmed).
-   `docker-compose.yml`: Docker services configuration (Nginx + PHP-FPM).
-   `nginx.conf`: Nginx server configuration.
