# SM-012 — Website posts: pick Instagram and Facebook posts for the websites (design)

**Tracker:** #47 website settings, #48 the per-post choice, #49 older and outside posts, #50 sending, #51 tests and the guide. Target 20 Dec 2026.
**Status:** the owner approved this design in chat on 6 Dec 2026 ("approve"). This file writes it down with the builder's details.
**Websites' side, already live (6 Dec 2026):** moggiesinternational.com WEB-144 (Website Tracker #124/#126, plugin 1.66.1) and moggies.in MI-055 (Moggies.in Tracker #56/#58). Both use the same signed receiver. The reference sender is `docs/social_post_sender.py` in the Website repo (`C:\Users\pravi\Local Sites\moggies\app`). The receiver's rules are in the header of `public/wp-content/mu-plugins/moggies-site/social-receiver.php` there.

## 1. Why

On 18 Nov 2026 the owner decided that no post goes on a website by itself. Each Instagram or Facebook post is picked for the .com, moggies.in, both or neither, and each site shows only its own picks. The reason is that raisin posts suit the .com buyers, export-services posts suit moggies.in clients, and the wrong audience should not see the wrong posts.

The websites show only what the app sends them. The app always calls out to the sites and the sites never call in, so the laptop is never opened to the internet. No Meta embed code goes on the sites, so the cookie notice does not change.

Today both sites show a hand-made list (22 Nov 2026: .com WEB-130, moggies.in MI-041). Once 3 posts from the app have arrived at a site, the received posts replace that hand-made list for good. So the app must first send the current hand-made picks, and the switch-over must look identical on the sites.

## 2. Goals

1. **Websites page (#47):** for each brand, its websites: name, address and the site's own key. The key is saved encrypted and never shown again. A **Test** button checks the key with a signed list request.
2. **Website posts list (#48/#49):** every live Instagram and Facebook post of the brand, read from Meta. It includes posts made in the app, on the phone, in Meta Business Suite or in Metricool.
   - One tick per website on each row, all off to start with.
   - Each row has an editable website caption, a picture description (alt text) and an AI tick.
   - Each row shows its state per site, e.g. "On .com ✓, moggies.in waiting".
3. **Ticks on the post page (#48):** the composer and the post page carry the same ticks, so a post can be picked before it goes out. The pick takes effect once the post is live, because the site needs its link.
4. **Sending (#50):**
   - When a pick is wanted and not yet on the site, the app sends the picture, the website caption, the date and the link.
   - Unticking a post takes it off the site.
   - Changing the caption, picture description or AI tick sends the post again.
   - Sending runs while the app is open and in the 09:00 daily run, with retries. Each day the app also compares its list with what each site holds and fixes any difference.
5. **Bring in today's picks first:** a one-time import of the hand-made lists from both sites, matched by post link, with the same captions, picture descriptions and AI flags. The first send then reproduces exactly what each site shows now.
6. **Tests and the guide (#51):**
   - Automated tests against a stand-in website that checks signatures as the real receiver does.
   - A "Website posts" section in `HOW_TO_USE.html`.
   - A card in the tracker's How to use panel.

## 3. Non-goals

- **LinkedIn posts.** The receivers accept only Instagram and Facebook.
- **Showing posts on other pages, or more than the newest 6.** The websites decide what to show: the home page, newest 6, hidden below 3 picks.
- **Statistics** (#27/#32). These come later, but they will reuse the list of live posts built here (§5.2), so build that list as a shared table, not as part of a screen.
- **Moving the hand-made lists out of the website code.** The sites stop using them after 3 received posts. Removing the code is the websites' own later clean-up.

## 4. Anti-goals: this fails even if it works if…

- **A post appears on a site that the owner did not tick.** Nothing is ticked by default, and no rule ticks anything.
- **The first sends change what visitors see in a visible way**, for example a different order, missing posts or a section that empties.
- **Ticking or editing website details reopens a post's approval.** Website details are not part of the social post: keep them out of `Approval`'s fingerprint.
- **The Dev copy sends to the live websites.** Dev runs in dry run, and website calls must obey the same rule (§5.6).
- **A site key shows up in a log, an error message or a page after saving.**

## 5. Design

### 5.1 Websites (#47)

New table `websites`: `id`, `brand_id` (cascade), `name` (e.g. "moggiesinternational.com"), `short_name` (".com", "moggies.in", used in states and column headers), `address` (https base URL, no trailing slash), `key` (text, encrypted with `Crypt::encryptString`, nullable until saved), `key_saved_at`, `last_test_at`, `last_test_result`, timestamps.

Filament page **Websites** under the brand (`/<brand>/websites`), in the left menu after LinkedIn. Each website has:
- name, short name and address;
- a key field that stays empty when shown, with the text "Saved on <date>" once a key is saved; a new value replaces the old key;
- **Test**: a signed `GET /wp-json/moggies/v1/social-posts`, which reports "Key works: the site holds N posts from the app" or the reason it failed (401 = wrong key, clock off by more than 5 minutes, site not reachable).

Seed the Moggies brand's two websites without keys: moggiesinternational.com (".com") and moggies.in ("moggies.in"). The owner copies each key from WordPress > Settings > Social posts.

### 5.2 The list of live posts (shared with #27 later)

New table `network_posts`: one row per live post on a network.
- `id`, `brand_id`, `network` (instagram | facebook), `external_id` (Meta's id), unique (`network`, `external_id`).
- `permalink`, `posted_at`, `kind` (photo | carousel | reel | video | text).
- `caption` (as on the network), `picture_url` (refreshed at each read, because Meta's CDN links expire).
- `post_target_id`, nullable: set when the app made the post, linked through `post_targets.external_id`.
- `gone_at`: set when Meta no longer returns the post.
- Website details: `website_caption` (nullable; when empty, the network caption with hashtags removed is used), `alt` (nullable; when empty, "Moggies International post" plus the first words of the caption), `ai` (bool, nullable).
- timestamps.

**Reading from Meta** (`NetworkPostSync`, read-only GETs with the brand's Meta key):
- Instagram `/{ig-id}/media`, all pages: `id, timestamp, caption, media_type, media_product_type, permalink, media_url, thumbnail_url`. A carousel's picture is its first child's `media_url`.
- Facebook `/{page-id}/posts` with the page token from `me/accounts`: `id, created_time, message, permalink_url, full_picture`.
- It runs:
  - in the daily 09:00 run;
  - on **Refresh from Meta** on the Website posts page;
  - right after the publisher marks a target published, for that one post.
- Default AI flag for app-made posts: the post's AI label (`AiLabel::applies`). Outside posts start unticked; the owner sets the tick.

**One row per post, not per network, for app posts that went to both:** when an app post was published to both Instagram and Facebook, the list shows only the Instagram row ("also on Facebook"), and the sites get the Instagram link. The Facebook twin of an app post is kept in the table but hidden from the list. Posts made outside the app cannot be matched, so they appear once per network, and the owner ticks whichever one they want.

### 5.3 Picks (#48, #49)

New table `website_picks`: `id`, `website_id` (cascade), `network_post_id` (nullable, cascade), `post_id` (nullable, cascade), `wanted` (bool), `state` (waiting | on_site | failed | removing | off), `sent_fingerprint`, `attempts`, `next_attempt_at`, `last_error`, `sent_at`, timestamps. Unique (`website_id`, `network_post_id`) and unique (`website_id`, `post_id`).
- **A tick on an app post that is not live yet** is stored with `post_id`. Once the post's network row exists (Instagram, or Facebook when there is no Instagram target), the pick moves to that `network_post_id`.
- **Unticking** sets `wanted = false`. If the post is on the site, the state becomes removing; otherwise the pick is simply off.
- **Fingerprint:** a hash of what the site gets: id, network, reel, link, date, website caption, alt, ai and the picture's source URL path without the query string. A wanted pick whose fingerprint differs from `sent_fingerprint` is sent again.

**Screens:**
- **Website posts** (left menu, under Posts): newest first.
  - Each row: thumbnail, date, network and kind, the first line of the caption, and one tick column per website.
  - Each row also shows its state per site, e.g. "On .com ✓", "moggies.in waiting", "moggies.in failed: <plain reason>".
  - A row action **Website details** edits the website caption (starting from the cleaned network caption), the picture description and the AI tick.
  - Filters: network, ticked for a site, made in the app.
  - Header actions: **Refresh from Meta** and **Send now**.
- **Composer and post page:** a "Show on website" section with one tick per website of the brand, and the website caption, picture description and AI tick. These fields are not in the approval fingerprint. A note says the post goes to the site once it is live.
  - On the post page's Sending block: the per-site state line.

### 5.4 Today's picks (one-time import)

`php artisan smm:websites:import-picks <file.json>` reads a file prepared by Claude from the two hand-made lists:
- .com `moggies-site/social-posts.php` POSTS: 4 posts;
- moggies.in `parts/social-posts.php`: 6 posts.

Each entry has `link`, `sites` (short names), `caption`, `alt` and `ai`. The command matches each entry by permalink to a `network_posts` row (so it runs after the first Meta read), sets the website details and creates wanted picks.
- It prints every match and every link it could not match, and changes nothing for a link it cannot match.
- It can be re-run safely.
- The pick sheet's reserve posts (moggies.in ig19, ig33, ig34, ig39) are **not** imported. The sites don't show them today, and ig19's picture carries the claims that conflict with the approved figures.

**Order on the sites:** each site shows the newest 6 by `date`, so the same set of posts gives the same order. The receiver switches after 3 arrivals. The sender sends picks oldest first, so the newest arrive together at the end and no visible half-state lasts beyond one sending pass.

### 5.5 Sending (#50)

`WebsiteSender` with `php artisan smm:websites:send` handles every wanted pick that is not on the site or whose fingerprint changed, and every removing pick. It goes per website, oldest post first.
- **Picture:** download `picture_url` (refresh it first through §5.2 if Meta returns 403 or 404), centre-crop to a square and scale to 600×600. Encode as WebP at quality 82, stepping down to 60 until it is at most 400 KB. Use GD, which has WebP in the App's PHP.
- **Body:** `{id, network: "Instagram"|"Facebook", reel, link, date (posted day, Asia/Kolkata), caption, alt, ai, image}`.
  - `id` is `ig-<media id>` or `fb-<post id>`, which stays the same across copies of the app.
  - `caption` is the website caption, with hashtags removed by the app as well.
- **Signing:** headers `X-Moggies-Timestamp` (Unix seconds) and `X-Moggies-Signature` = hex HMAC-SHA256 of `"<ts>\n<METHOD>\n<route>\n<raw body>"` with the site key, where route is the path after `/wp-json`. Removal is `DELETE /moggies/v1/social-posts/<id>`; if the site refuses DELETE (405), send `POST` with `X-HTTP-Method-Override: DELETE`, signed as DELETE. Send a browser-like User-Agent, as the reference sender does.
- **Results:** 2xx means `on_site` (or `off` after a removal). 401 means failed, "the site refused the key: save the key again", with no retries until the key changes. 4xx with a message means failed, with the site's message. Network errors and 5xx get retries.
- **Retries:** 3 short retries (after 1, 5 and 15 minutes), then the next daily run, as the publisher does. A failure shows on the row and once in the bell.
- **When it runs:**
  - In `smm:serve`'s loop, at most once a minute, only when a pick is waiting, failed and due, or removing (a cheap database check first). Started as its own process, like `smm:publish-due`.
  - In `smm:daily` after the Meta read.
  - On **Send now**.
- **Daily compare:** a signed GET per site lists the ids it holds.
  - An id the site holds that the app has as off or unknown is removed.
  - A pick the app has as on the site that the site lacks is sent again.
- **Post gone from the network:** when the Meta read marks a post gone, its picks are removed from the sites and the owner gets one bell message, because a link to a deleted post must not stay on a site.

### 5.6 Dry run and safety

- In dry-run mode (Dev), `WebsiteSender` sends nothing to a website whose address is not on the allow-list `smm.websites.dry_run_hosts`. The default list is `moggies.local` (the .com local copy) and `moggies.inadmin` (the moggies.in local copy). Every other address gets a clear refusal on the row.
- **Test** (a signed GET) is allowed everywhere, because it changes nothing.
- Keys are never logged. HTTP errors are reduced to the status and the site's message.

## 6. Approaches considered

- **A. One shared list of live posts (chosen).** The list holds every live Instagram and Facebook post, whoever made it, with the website ticks on each row; the post page carries the same ticks.
  - One place to pick, and outside posts and app posts behave the same.
  - The same table later feeds the daily statistics (#27).
  - It needs a Meta read, which the app can already do.
- **B. Ticks only on app posts, plus a separate import screen for older posts.** Two places to pick, two sending paths, and no reuse for #27. Rejected.
- **C. The websites pull posts from Meta themselves** (Smash Balloon or similar). The owner rejected this on 18 Nov: it puts Meta code and cookies on the sites, and it can't keep the per-site picks.

## 7. Calls made by Claude (owner can change)

- A post that went to both networks shows once, linked to Instagram.
- The default picture description is "Moggies International post: <first words>". The AI tick on outside posts starts off.
- Reserve picks from the 22 Nov pick sheet are not imported.
- The send order is oldest first, and the site picture is a 600 px square WebP of the first picture or the Reel's cover.
- A post deleted on Instagram or Facebook comes off the sites by itself, with a bell message.

## 7a. Builder check, settled (6 Dec 2026)

A fresh reviewer read this doc as the builder would. Its questions are settled below. Entries marked "Claude's call" are mine and the owner can change them.

1. **Can the Meta key read every post?**
   - **Instagram:** yes, proven twice through App's key: 22 Nov 2026 (all 44 posts, with `media_url` and `thumbnail_url` for Reels) and 6 Dec 2026 (49 media).
   - **Facebook:** 2 posts read on 22 Nov and 4 on 6 Dec, with the page token from `me/accounts`.
   - **Fallback (Claude's call):** a post that Meta returns without a picture URL is listed with the note "no picture from Meta" and cannot be ticked. No hand upload in this part.
2. **Keeping the switch-over invisible (Claude's call):**
   - A site that holds fewer than 3 app posts is in switch-over mode. Before sending anything to it, the sender first prepares every wanted pick's picture (download and WebP).
   - It sends them in one pass only when all are ready. If any picture fails, nothing is sent to that site and the row says why, so the site keeps its hand-made list.
   - If a send fails mid-pass after that, the normal 1-minute retry applies.
   - The receiver keeps the newest 30: the Website posts page shows a note when a site has more than 30 ticks ("the site keeps the newest 30"), with no hard block.
3. **Matching the hand-made posts (Claude's call):**
   - Links are compared by network and short code: Instagram `/p/<code>` and `/reel/<code>` are the same post. Host (`www.`, `m.`), trailing slash and query are ignored.
   - All 10 hand-made posts are Instagram posts from the 22 Nov read.
   - If any entry for a site can't be matched, the import creates **no** picks for that site and lists what is missing. Nothing is sent to it, so it keeps its hand-made list until that is fixed.
4. **Posts are never moved to another network after publishing** (the app has no such action).
   - If a post's site id ever changes (`fb-` to `ig-`), the old entry is removed and the new one is sent.
   - Choosing the Facebook link instead of Instagram's for a twin is not offered (Claude's call).
5. **The AI tick is copied once**, when the network row is first created (from `AiLabel::applies` for app posts, off for outside posts), and is then edited only by the owner. A later rule change never re-sends posts.
6. **Dry run** is the existing `smm.publish_mode` (`SMM_PUBLISH_MODE`, default `dry-run`).
   - The allow-list `smm.websites.dry_run_hosts` defaults to `moggies.local` and `moggies.inadmin`, the two local WordPress copies.
   - Tests register their stand-in host in test config.
7. **WebP:** Dev and App use the same PHP install (winget PHP 8.5, GD with WebP checked 6 Dec 2026). A picture still over 400 KB at quality 60 makes the pick fail with a plain reason.
8. **Times:** `posted_at` is stored in UTC. The site `date` is that moment's day in Asia/Kolkata.
9. **Just-published posts:** the pick stays waiting on `post_id` until the Meta read returns the post. If Instagram lags, the next read (in the next sending pass or the daily run) picks it up. Nothing blocks.

## 8. Left to the builder

- Exact Filament components and layout.
- The menu order.
- How the per-site state is drawn.
- Test structure.
- The JSON import file's exact field names.
- Migration names.
- Whether `NetworkPostSync` pages with `after` cursors or a `limit`.

## 9. After the merge (owner and Claude)

1. Pull App, migrate, `optimize:clear`, `smm:doctor`.
2. The owner saves both site keys in App (Websites page) and presses Test on each.
3. Refresh from Meta in App, then `smm:websites:import-picks` with Claude's file.
4. Check the matches, then Send now.
5. Claude checks both live home pages: same 4 posts on .com and 6 on moggies.in, same order, and the pictures load.
6. Records:
   - SMM tracker #47 to #51 done.
   - Website Tracker #124/#126 and Moggies.in #56 marked done, live with the first app send.
   - Website and moggies.in logs.
   - The How-to card, the local copy and the Tracker Summary.
