---
title: "Server Sizing Guide"
description: "Choose the right CPU, RAM, and storage for Total CMS with guidance on APCu cache tuning, PHP-FPM workers, Redis setup, and multi-site hosting."
---

# Server Sizing Guide

This guide helps you choose the right server resources for running Total CMS 3. Whether you're hosting a single site or managing multiple sites on one server, understanding what drives CPU, memory, and disk usage will help you make informed decisions.

## Quick Reference

| Server Size | CPU | RAM | Storage | Best For |
|-------------|-----|-----|---------|----------|
| Starter | 1 core | 1 GB | 10 GB | Personal site, low traffic, small content |
| Small | 1-2 cores | 2 GB | 25 GB | Client site, moderate traffic |
| Medium | 2-4 cores | 4 GB | 50 GB | Active site with image processing, multiple sites |
| Large | 4+ cores | 8+ GB | 100+ GB | High traffic, large collections, many sites |

---

## CPU: When More Cores Help

Each visitor request is handled by a single CPU core. More cores means your server can handle more visitors simultaneously without slowing down.

### What Uses CPU

**Image Processing (Heaviest CPU Consumer)**
When a visitor requests a resized, cropped, or watermarked image for the first time, your server does the actual image manipulation in real time. This is the single most CPU-intensive operation in Total CMS. Once processed, the result is cached to disk so subsequent requests for the same image are fast.

- Resizing a large photo to a thumbnail: moderate CPU
- Applying an image watermark: high CPU
- Applying a text watermark: moderate CPU
- Combined image + text watermark: very high CPU (two-pass rendering)
- Format conversion (e.g., JPEG to WebP): moderate CPU

**Twig Template Compilation**
The first time a Twig template is loaded, it gets compiled to PHP. This costs some CPU but only happens once — after that, the compiled version is cached. If OPcache is enabled (recommended), the compiled PHP is cached in memory for even faster loading.

**Collection Filtering and Search**
When visitors browse filtered content (e.g., blog posts by category, products by price range), Total CMS filters the collection in memory using PHP. For small to medium collections (under 10,000 objects), this is very fast. For larger collections, filtering takes more CPU time since it scans through all objects.

**Background Jobs (Job Queue)**
Several operations run as background jobs that consume CPU:

- **Index rebuilding** — Saving an object writes one row to the collection's table and rebuilds nothing, so a save costs the same in a small collection and a large one. A full rebuild reads every object file. It runs when it is asked for (`tcms repair:index`, the admin's Rebuild Index, `tcms deploy`), at the end of an import, after a schema is saved (queued, for each JSON or markdown collection that uses the schema), and once per collection after an update to 3.7 (queued by the update, or on the collection's first read if that comes sooner). For a collection with thousands of objects that is a noticeable CPU spike, which is why a deploy queues it.
- **Large imports** — Importing content via JumpStart or migrating from another CMS processes objects one at a time. Each object goes through saving, cache invalidation, and index updating. Importing hundreds or thousands of objects is CPU-intensive and can take several minutes.
- **Factory data generation** — Generating test content with the Factory system creates objects with randomized data, which adds image processing on top of the normal save overhead.

These jobs run as a single-threaded CLI process, so they won't benefit from multiple cores directly — but having extra cores prevents background jobs from competing with visitor requests.

### What to Expect When Adding Cores

**1 core → 2 cores:**
The biggest improvement you'll feel. With 1 core, a single image processing request can block all other visitors. With 2 cores, one core can handle image work while the other serves regular page requests. This is the most impactful upgrade for sites that use ImageWorks.

**2 cores → 4 cores:**
Noticeable improvement for sites with moderate traffic or heavy image processing. Four simultaneous visitors can each get a fast response. If you're running multiple sites on the same server, this helps prevent one busy site from slowing down the others.

**4+ cores:**
Primarily beneficial for high-traffic sites or servers hosting many sites. Each additional core adds capacity for one more simultaneous request.

### CPU Tips

- **Install the Imagick PHP extension.** Total CMS uses Imagick for image processing when available, falling back to GD if not. Imagick is significantly faster than GD, especially for large images. This is one of the easiest performance wins available.
- **OPcache is free performance.** It caches compiled PHP bytecode in memory, eliminating recompilation on every request. Most PHP installations have it enabled by default.
- The job queue runs as a single-threaded CLI process. Adding more cores won't speed up an individual job, but it prevents jobs from competing with visitor requests.

---

## RAM: When More Memory Helps

Memory in Total CMS serves three main purposes: running PHP itself, powering the cache system, and handling content operations.

### How Total CMS Uses Memory

**PHP Request Processing**
Every web request needs memory to run. A typical Total CMS page request uses 20-40 MB of memory. PHP-FPM (the standard way PHP handles web requests) runs multiple worker processes, and each worker needs its own memory allocation. More RAM means you can run more workers, which means more simultaneous visitors.

A rough formula for PHP-FPM workers:
```
Available workers = (Total RAM - 512 MB for OS) / 40 MB per worker
```

For example:
- 1 GB RAM ≈ 12 workers
- 2 GB RAM ≈ 37 workers
- 4 GB RAM ≈ 87 workers

In practice, you won't need this many workers on most sites. The default PHP-FPM configuration is fine for most setups.

**Caching (The Biggest Reason to Add RAM)**
Total CMS uses a multi-layer cache system. The faster layers live in RAM, and giving them more space dramatically improves response times.

The cache priority order is:

1. **APCu** (fastest) — lives in PHP's memory space, no network overhead. Stores collection indexes, object data, schema definitions, and API responses. This is the single biggest beneficiary of extra RAM.
2. **Redis** (fast) — separate memory-based service. Good for multi-server setups or when you want cache to survive PHP restarts.
3. **Memcached** (fast) — similar to Redis, alternative option.
4. **Filesystem** (slowest) — disk-based fallback. Always available but much slower than memory-based caches.

When data is in APCu, it's served in microseconds. When it falls back to the filesystem, it takes milliseconds — orders of magnitude slower. More RAM for APCu means more of your content stays in the fast cache.

**What Gets Cached and For How Long:**

| Data | Cache Duration | Why It Matters |
|------|---------------|----------------|
| Collection indexes | 1 hour | Loaded on almost every page that lists content |
| Individual objects | 4 hours | Loaded when viewing any single content item |
| Schema definitions | 4-24 hours | Loaded on every admin and front-end request |
| API responses | 30 minutes | REST API calls cache their results |
| Twig templates | Until changed | Compiled PHP files cached on disk + OPcache |
| Processed images | Indefinitely | Cached on disk after first generation |

**Large Content Operations**
When filtering or sorting large collections, the entire collection index is loaded into memory. For most sites this is negligible, but collections with tens of thousands of objects will use more memory per request. JumpStart imports and exports stream data to avoid loading everything at once, but the job queue process defaults to a 512 MB memory limit for safety.

### What to Expect When Adding RAM

**1 GB → 2 GB:**
The most impactful upgrade. With 1 GB, there's barely enough room for the OS, PHP workers, and APCu cache. At 2 GB, you can comfortably run 15-20 PHP-FPM workers and allocate 128-256 MB to APCu. Pages that rely on cached content will respond noticeably faster, and the admin interface will feel snappier because schema and collection data stays in cache longer.

**2 GB → 4 GB:**
Meaningful improvement for active sites. You can allocate 256-512 MB to APCu, keeping more collection data in fast memory. This is especially noticeable on sites with many collections or large image galleries where there's a lot of metadata to cache. You also have headroom for more PHP workers to handle traffic spikes.

**4 GB → 8 GB:**
Primarily beneficial for servers hosting multiple sites, sites with very large collections (10,000+ objects), or if you're running Redis alongside PHP. At this level, you can give APCu 512 MB-1 GB, run 50+ PHP workers, and still have comfortable headroom.

**8 GB+:**
For high-traffic servers or those hosting many sites. Consider running a dedicated Redis instance at this level for cache that persists across PHP restarts and can be shared between sites.

### RAM Tips

- **Increase APCu cache size** by setting `apc.shm_size` in your `php.ini`. The default is often 32 MB, which fills up quickly. Set it to at least 128 MB for a single site, or 256-512 MB for multiple sites.
- **Monitor your APCu hit rate** in the admin Cache Manager. If it drops below 80%, your cache is too small and frequently evicting data. Increase `apc.shm_size`.
- Redis and Memcached are optional. For a single server running one or two sites, APCu alone with a filesystem fallback is usually sufficient. Add Redis when you need cache that survives PHP restarts or when scaling to multiple servers.

---

## Disk Space

Disk usage in Total CMS comes from three areas:

**Content Data**
JSON files in the `tcms-data` directory. Text-based content is very compact — even thousands of blog posts only take a few megabytes. The data itself is rarely a storage concern.

**Uploaded Media**
Images, files, and depot uploads are the primary consumers of disk space. A single high-resolution photo can be 5-15 MB. A gallery-heavy site with hundreds of images can easily reach several gigabytes.

**Image Cache**
Every unique combination of image + processing parameters (size, crop, format, watermark) creates a cached file on disk. A single source image displayed at three different sizes creates three cached files. This can grow significantly on image-heavy sites. Sizes that your pages no longer use stay on disk until you clear them: see [Clearing images nobody requests](docs/twig/imageworks#clearing-images-nobody-requests).

**Recommendations:**
- **10 GB** — small sites with limited media
- **25-50 GB** — typical client sites with image galleries
- **100+ GB** — media-heavy sites, large depot file repositories, or multiple sites

**SSD vs HDD:** SSD is strongly recommended. Total CMS reads and writes many small JSON files, and the image cache benefits greatly from fast random read speeds. The difference is especially noticeable in the admin interface and on pages that load many images.

---

## Large Collections

Most collections never need any of this. Read on if a collection holds tens of thousands of objects.

### What gets slower

It depends on how a page asks for its objects.

- **[`cms.collection.query()`](docs/twig/collections#query), the REST query, MCP `query_collection` and the admin's collection table** read only the page they show. The filter, the sort and the page run in the collection's table, so a page of 20 costs about the same in a collection of 500 and one of 50,000. The result is cached until the collection is next saved.
- **`cms.collection.objects()`, a search, the sitemap and an RSS feed** load the collection's whole listing into memory: one row per object. A row holds the properties in the schema's [Listing Properties](docs/schemas/reference#index) (`index`), or every property when that list is empty. Its size grows with the number of objects and with how much text each row carries.

Measured on a development machine with 50,000 posts, for the first request after a save (nothing cached):

| Page | 3.6 | 3.7 |
|---|---|---|
| Published posts, newest first, page 3 | 0.54 s, 250 MB | 0.03 s, under 1 MB |
| The next page of the same listing | 0.21 s | 0.002 s |
| Every post by title, A to Z | 0.68 s, 250 MB | 0.004 s |
| Posts in one category, newest first | 0.39 s, 250 MB | 0.015 s |
| Published posts with one tag, newest first | 0.42 s, 250 MB | 0.08 s |
| The same listing over the REST API | 0.55 s, 250 MB | 0.003 s |
| The admin table's filter box | 0.56 s, 250 MB | 0.37 s, under 1 MB |

A cached page takes under a millisecond in both. A filter on a list (a tag), and the admin table's filter box, still test every object, which is why they are the slowest rows.

Saving is not on this list. Since 3.7 a save writes one row, so it does not slow down as a collection grows.

A collection that code writes to constantly and nobody edits by hand (orders, logs) can go a step further and be a [SQLite collection](docs/collections/storage-format#the-sqlite-format): its objects are rows only, with no file per object. A save there is one synced row write, and a lookup by a listed property (an order by its payment reference) reads the matching rows and not the whole listing. Commerce stores its orders, transactions, carts and subscriptions this way.

For the pages that do load the whole listing, these figures show the scale. They were measured on a 1 CPU / 1 GB server with default PHP settings, on 3.6, when the index was a JSON file; the 3.7 table has not been measured on this server yet:

| Objects | Index file | Memory for one listing request | Pages, one visitor at a time |
|---|---|---|---|
| 10,000 | about 10 MB | about 30–50 MB | 0.2–0.3 s |
| 50,000 | about 49 MB | about 170 MB | 0.1–0.7 s |

At 50,000 objects, a single visitor is still fast. The problem is several visitors at once: five requests that each load the whole listing need more memory than a 1 GB server has, so it starts swapping and every page slows down. A listing built with `query()` does not load it.

Saving is where 3.7 differs. Measured on a development machine with 50,000 posts, one save took 0.55 s and 222 MB on 3.6 with Queue Rebuild on Save switched on (58 s with it off, because every object file was read again). On 3.7 the same save takes 0.04 s and 18 MB, at 50,000 objects and at 10,000 alike.

**Disk.** A collection's table holds every property of every object, not only the listed ones, so it is about as large as the object files themselves. Those 50,000 posts are 226 MB of files and a 275 MB table, where the 3.6 index was 49 MB. Plan for a large collection to use about twice the disk it did.

### What to do about it

These are listed with the most effective first.

1. **Keep the listing lean.** In the schema's [Listing Properties](docs/schemas/reference#index) (`index`), list only the fields that listings filter, sort or display. An empty list returns every property, which is convenient for a small collection and too much for a large one. Leave out long fields such as a post's body or an HTML summary: they are usually most of a listing's size, and a detail page reads the object itself, not the listing.

   ```json
   "index": ["id", "title", "date", "category", "image"]
   ```

2. **Ask for only the page you show.** Replace `cms.collection.objects()` piped through `filterCollection`, `sortCollection` and `paginate` with [`cms.collection.query()`](docs/twig/collections#query). It takes the same filter and sort rules and reads one page from the collection's table, where `objects()` reads every object's row first. This is the change that matters most in a large collection.

   ```twig
   {% set result = cms.collection.query('posts', {sort: 'date:desc', limit: 20, page: 1}) %}
   ```

3. **Give one listing its own smaller index.** A [Data View](docs/collections/data-views) (Pro edition and above) saves a filtered set of objects with only the fields you choose, and it is rebuilt on a schedule. A listing that reads a Data View never loads the full collection index.

4. **Cache the rendered listing.** Wrap the listing in [`{% cache %}`](docs/twig/cache-tag). For a collection that is edited often, use a short `ttl` and no `tags`. A tag clears the cached copy on every save, so while editors are working, visitors keep rebuilding it. With a short `ttl`, visitors keep getting the cached copy and it refreshes on its own.

   ```twig
   {% cache 'latest-posts' ttl=60 %}
       {# listing #}
   {% endcache %}
   ```

   On the test server at 50,000 objects, while editors were saving, a tagged cache gave visitors a 95th-percentile page time of 37 seconds. `ttl=60` without tags gave 0.5 seconds.

5. **Size the server by memory, not cores.** A page that still loads the whole listing (`objects()`, a search) needs about 170 MB per busy worker for a 50,000-object collection. If such pages get real traffic, lower PHP-FPM's `pm.max_children` so those workers fit in RAM without swapping.

---

## Running Multiple Sites on One Server

Each Total CMS installation runs independently with its own data directory, cache, and configuration. When hosting multiple sites on the same server, resources are shared and you need to plan accordingly.

### How Resources Are Shared

**CPU:** Each site's visitors compete for the same CPU cores. If Site A is processing images while Site B gets a traffic spike, both slow down. Plan for the combined peak load of all sites.

**RAM — PHP Workers:** All sites share the same pool of PHP-FPM workers (unless you configure separate pools per site). Each worker handles one request at a time regardless of which site it's serving.

**RAM — APCu Cache:** All sites share the same APCu memory space. Each site's collection data, schemas, and indexes compete for cache room. With a small APCu allocation, busy sites can evict other sites' cached data, causing cache misses and slower responses.

**RAM — OPcache:** OPcache belongs to the PHP service, not to a site. Every site under the same PHP-FPM service shares one block of memory and one file table, and each installation's PHP files are cached separately because they sit in different folders. When the memory or the table fills up, PHP stops caching new files or empties the whole cache, and every site compiles its code again.

**Disk:** Each site has its own `tcms-data` directory and image cache. Disk usage is additive across all sites.

### Multi-Site Sizing Guidelines

| Sites | CPU | RAM | APCu Size | Storage |
|-------|-----|-----|-----------|---------|
| 2-3 small sites | 2 cores | 2-4 GB | 256 MB | 25-50 GB |
| 3-5 active sites | 4 cores | 4-8 GB | 512 MB | 50-100 GB |
| 5-10 sites | 4+ cores | 8-16 GB | 1 GB | 100-200 GB |
| 10+ sites | 8+ cores | 16+ GB | 2 GB | 200+ GB |

### Multi-Site Tips

- **Increase APCu size proportionally.** A good starting point is 64-128 MB per site. Monitor the hit rate and increase if it drops below 80%.
- **Size OPcache for every site together.** See [OPcache Settings](#opcache-settings). The PHP defaults fit two or three sites, not thirty.
- **Consider Redis** for multi-site servers. Redis runs as a separate service with its own dedicated memory, making cache behavior more predictable than APCu which is shared across all PHP processes.
- **Separate PHP-FPM pools** per site (if your hosting allows it) prevents one busy site from consuming all workers and starving other sites.
- **Stagger maintenance tasks.** If multiple sites run JumpStart imports or cache clears simultaneously, they'll compete for CPU and memory. Schedule these at different times.
- **Monitor individual sites.** Each site's admin Cache Manager shows its own cache hit rates and performance metrics. A drop in one site's hit rate may indicate the shared cache is too small.

---

## Cache Configuration

Tuning your cache settings is one of the most effective ways to improve Total CMS performance. The admin Cache Manager shows hit rates and memory usage for each backend — use it to guide your tuning.

The **Cache Sizing Advisor** (Utilities → Cache Sizing Advisor) does the arithmetic for you. It measures this site's data and recommends a size for APCu, Redis and Memcached, and it reads OPcache as PHP reports it right now: how full the memory, the file table and the strings buffer are, how often OPcache has emptied itself, how much of it this site uses, and the `php.ini` lines to change.

### APCu Settings

APCu is the fastest cache layer and the one most worth investing RAM into. Configure it in your `php.ini`:

```ini
; Total memory allocated to APCu
; Default is often 32M, which is too small for most Total CMS sites
apc.shm_size = 128M

; Maximum number of cached entries (default 10000 is usually fine)
apc.entries_hint = 10000

; Enable APCu for CLI scripts (needed for job queue cache access)
apc.enable_cli = 1
```

**Recommended `apc.shm_size` by setup:**

| Setup | Recommended Size | Why |
|-------|-----------------|-----|
| Single small site | 64-128 MB | Enough for indexes, schemas, and frequently accessed objects |
| Single active site | 128-256 MB | Room for larger collections and more object data in cache |
| 2-5 sites on one server | 256-512 MB | All sites share the same APCu pool |
| 5-10 sites on one server | 512 MB-1 GB | Prevents busy sites from evicting other sites' cached data |
| 10+ sites or large collections | 1-2 GB | Keeps hit rates high across many sites |

**How to know if you need more:** Check the Cache Manager in the admin. If your APCu hit rate is below 80%, the cache is evicting data too frequently — increase `apc.shm_size`. The Cache Manager also shows memory usage percentage; if it stays above 90%, the cache is full and needs more room.

### OPcache Settings

OPcache keeps compiled PHP code in memory. Three settings decide how much fits:

```ini
; Memory for compiled code, in MB (default 128)
opcache.memory_consumption = 128

; How many files the cache can hold (default 10000)
opcache.max_accelerated_files = 10000

; Memory for strings that many files share, in MB (default 8)
opcache.interned_strings_buffer = 16
```

A Total CMS site in everyday use caches about 1,500 PHP files, which take 20-25 MB. OPcache counts about two entries in its file table for each file. Measured on Total CMS 3.7 with PHP 8.4; a site with many extensions uses more.

**Starting points:**

| Setup | `memory_consumption` | `max_accelerated_files` | `interned_strings_buffer` |
|-------|----------------------|-------------------------|---------------------------|
| 1-3 sites | 128 | 10000 | 16 |
| 4-10 sites | 384 | 50000 | 32 |
| 10-30 sites | 1024 | 100000 | 64 |
| 30+ sites | 32 MB per site | 5,000 per site | 64 |

Other PHP apps on the same service (WordPress, a shop, a forum) use the same memory, so add room for them.

**How to know if you need more:** Open the Cache Sizing Advisor on any one of the sites. It reports on the whole PHP service, so one site is enough. Change the settings when it shows:

- **Memory or cached files above 80%.** Once either is full, new files are compiled on every request.
- **OPcache emptied itself.** PHP does this when the memory or the file table runs out. Every site then compiles its code again, and visitors feel it as a slow minute across the whole server.
- **Shared strings above 80%.** Strings that no longer fit are stored again with each file, so the memory fills faster.

A change to these settings needs a restart of PHP, and the restart empties OPcache for every site. Check the advisor again after the sites have had some traffic: a cache that was emptied a few minutes ago always looks roomy.

### Redis Settings

Redis is configured in your `redis.conf` file (not in PHP). Total CMS connects to Redis at `127.0.0.1:6379` by default.

```conf
# Maximum memory Redis can use
# If not set, Redis will use all available memory
maxmemory 256mb

# What happens when maxmemory is reached
# allkeys-lru evicts least recently used keys (recommended for caching)
maxmemory-policy allkeys-lru

# Optional: require a password
# requirepass your-password-here
```

**Recommended `maxmemory` by setup:**

| Setup | Recommended Size | Notes |
|-------|-----------------|-------|
| Single site | 128-256 MB | Supplements APCu, survives PHP restarts |
| Multiple sites | 256-512 MB | Shared across all sites on the server |
| High traffic | 512 MB-1 GB | Keeps more data cached between restarts |

**When to use Redis:**
- You want cache to persist across PHP restarts (APCu is cleared when PHP restarts)
- You're running multiple sites and want more predictable cache behavior
- You're planning to scale to multiple servers (Redis can be shared across servers, APCu cannot)

**When APCu alone is enough:**
- Single server with 1-2 sites
- You don't mind cache warming up after PHP restarts
- You'd rather keep things simple

### Memcached Settings

Memcached is an alternative to Redis. Total CMS connects to `127.0.0.1:11211` by default. Configure memory allocation when starting Memcached:

```bash
# Start with 256MB of memory
memcached -m 256
```

Most users should choose either Redis or Memcached, not both. Redis is generally recommended for its richer feature set.

---

## Server Configuration Checklist

### PHP Extensions (Required)
- **json** — data storage and API
- **mbstring** — UTF-8 string handling
- **fileinfo** — file type detection
- **pdo_sqlite** — every collection's table (its index), SQLite collections, the job queue and the bulk mailer log (cron PHP too)

### PHP Extensions (Recommended)
- **Imagick** — significantly faster image processing than GD
- **APCu** — in-memory caching (biggest single performance improvement)
- **OPcache** — bytecode caching (usually enabled by default)
- **intl** — internationalization and date formatting

### PHP Settings to Review

```ini
; Memory per PHP process (default is often 128M, sufficient for most sites)
memory_limit = 128M

; APCu cache size (increase from default 32M)
apc.shm_size = 128M       ; single site
; apc.shm_size = 256M     ; 2-5 sites
; apc.shm_size = 512M     ; 5+ sites

; OPcache (usually enabled by default). One cache for every site on this
; PHP service: see "OPcache Settings" above for more than three sites.
opcache.enable = 1
opcache.memory_consumption = 128
opcache.max_accelerated_files = 10000
opcache.interned_strings_buffer = 16

; Upload limits (adjust based on your media needs)
upload_max_filesize = 64M
post_max_size = 64M

; Execution time (sufficient for most operations)
max_execution_time = 30
```

### Optional Services
- **Redis** — recommended for multi-site or high-traffic setups
- **Memcached** — alternative to Redis
- **Cron** — needed if using the job queue for background imports

---

## Monitoring and Troubleshooting

### Signs You Need More CPU
- Pages take a long time to load when images are being processed for the first time
- The server becomes unresponsive during traffic spikes
- JumpStart imports or large collection imports take excessively long

### Signs You Need More RAM
- APCu hit rate below 80% (check in admin Cache Manager)
- PHP-FPM logs show "max children reached" warnings
- Pages load slowly even after content has been visited before (cache eviction)

### Signs You Need More Disk
- Image cache directories growing faster than expected
- Upload failures due to insufficient space
- Slow disk I/O on HDD (consider upgrading to SSD)

### Emergency Cache Clearing
If your server becomes unresponsive due to cache issues, Total CMS provides an emergency endpoint at `/api/emergency/cache/clear` that can be accessed without logging into the admin.
