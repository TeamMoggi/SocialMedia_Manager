# SM-012 Website Posts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The owner ticks Instagram and Facebook posts for moggiesinternational.com and/or moggies.in in the app, and the app sends each pick (picture, website caption, date, link) to that site's signed receiver, takes it off when unticked, and keeps both in step.

**Architecture:**
- **Tables:** three new tables, `websites`, `network_posts` and `website_picks`, plus three website columns on `posts`.
- **Classes under `app/Domain/Websites`:**
  - `SiteClient`, the only HTTP client to the sites. It signs requests, follows the dry-run allow-list and returns plain errors.
  - `NetworkPostSync` reads live posts from Meta.
  - `SitePicture` makes the 600 px WebP.
  - `Picks` handles ticks, details and fingerprints.
  - `WebsiteSender` handles sending, removal, retries, the switch-over gate and the daily compare.
- **Commands:** `smm:websites:send` and `smm:websites:import-picks`.
- **Hooks:**
  - `smm:daily` runs the read, then the send with the compare.
  - `smm:serve` starts a send pass at most once a minute when there is work.
- **Screens:** a Websites page, a Website posts resource, a "Show on website" header action on the post page, and a section in the composer.

**Tech Stack:** Laravel 13, Filament 5, PHP 8.5 (GD with WebP), PHPUnit, `Http::fake` (stray requests are already blocked in `tests/TestCase.php`).

**Spec:** `docs/superpowers/specs/2026-12-06-sm-012-website-posts-design.md`. Read it first, including §7a.

**Working copy:** `D:\Pravin\Moggi\SocialMedia_Manager\Dev` on branch `feat/sm-012-website-posts`, made from `origin/main` 401040d. The design is committed there as dd88c49.
- Never touch `App` or `Data`.
- Run tests with `php vendor/bin/phpunit`, with `TEMP` and `TMP` set to a private folder, e.g. `$env:TEMP='D:\Pravin\Moggi\SocialMedia_Manager\DevTemp'; $env:TMP=$env:TEMP` (a parallel suite shares `%TEMP%\smm-test-data`).
- Write PHP files with the Write or Edit tool, never with Bash heredocs, because heredocs eat backslashes.
- Commit with `git commit -F <file>`.
- The owner approves each commit: show the diff summary and wait.

## Global Constraints

- **Receiver** (both sites, the same protocol):
  - Base `<address>/wp-json`. Routes `GET /moggies/v1/social-posts` returns `{ok, posts: [ids]}`. `POST /moggies/v1/social-posts` returns `{ok, id, held}`. `DELETE /moggies/v1/social-posts/<id>` returns `{ok, id, removed}`.
  - Errors are WP_Error JSON `{code, message, data:{status}}`: 401 unsigned, 400 invalid, 500 store.
- **Signing:**
  - Header `X-Moggies-Timestamp` is Unix seconds.
  - Header `X-Moggies-Signature` is `hash_hmac('sha256', "<ts>\n<METHOD>\n<route>\n<raw body>", <key>)` in lowercase hex. The route is the path after `/wp-json`. A GET has an empty body.
  - Also send `Content-Type: application/json` and `User-Agent: Mozilla/5.0 (Moggies SocialMedia Manager)`.
  - DELETE fallback when the site answers 405: `POST` with `X-HTTP-Method-Override: DELETE`, signed as `DELETE`.
- **Body:** `{id, network: "Instagram"|"Facebook", reel: bool, link, date: "YYYY-MM-DD", caption, alt, ai: bool, image: base64}`.
  - `id` is `ig-<media id>` or `fb-<post id>` and must match `^[A-Za-z0-9_-]{1,64}$`. Facebook ids contain `_`, which is allowed.
  - `caption` is 1 to 600 characters after hashtags are removed.
  - `alt` is 1 to 250 characters.
  - `date` is not in the future, and is the day in Asia/Kolkata.
- **Picture:** a square WebP of 600×600, at most 409600 bytes. Start at quality 82 and step down by 6 to 60. If it is still too big, fail with "The picture is too large for the website even at low quality."
- **Clock window** is 300 s. A 401 is "The site refused the key: save the key again on the Websites page." There are no retries until the key changes (`key_saved_at` is newer than the failure).
- **Retries:** at 1, 5 and 15 minutes, then the next daily run. Each pick gets one bell message per failure streak.
- **Switch-over gate:** a site with fewer than 3 `on_site` picks gets nothing until every wanted pick for it has a ready picture. Then all of them go in one pass, oldest `posted_at` first.
- **Dry run:** `config('smm.publish_mode') !== 'live'` means only hosts in `config('smm.websites.dry_run_hosts')` (default `['moggies.local', 'moggies.inadmin']`) get POST or DELETE. Others fail with "Test copy: sending to <host> is switched off (dry run)." GET (Test, compare) is always allowed.
- **Secrecy:** never put a site key in a log, exception, notification or page HTML. The key is stored with `Crypt::encryptString`.
- **Approval:** website columns and picks never enter `Approval::fingerprint()`.
- **Wording:** plain, owner-facing English, like `MetaError::plain()`. Short site names are `.com` and `moggies.in`.

## Review Focus

1. **A Meta picture link that has expired** (`picture_url` gives 403 or 404 at send time). Expected: re-read that one post from Meta and retry once in the same pass, and only then fail. The test is in Task 7.
2. **A long Instagram caption or one that is only hashtags.** Expected: the cleaned caption is cut at a word boundary to at most 600 characters with "…". When nothing is left, fall back to "Moggies International on <Network>". The test is in Task 5.
3. **A pick for a post that went to both Instagram and Facebook.** Expected: only the Instagram row shows, and the site gets the `ig-` id and the Instagram link. The Facebook twin never shows as a separate row and is never sent. Tests are in Tasks 4 and 9.
4. **A site that holds ids the app doesn't know or has unticked** (for example left over from manual tests). Expected: the daily compare removes ids the app has as off, and leaves unknown ids alone unless they follow the app's pattern `ig-`/`fb-`. The test is in Task 7.
5. **The key saved again after a 401.** Expected: the failed picks become due at once on the next pass, with no waiting for the daily run. The test is in Task 7.

---

### Task 1: Tables, models, config and the two Moggies websites

**Files:**
- Create:
  - `database/migrations/2026_12_06_100000_create_website_tables.php`
  - `app/Models/Website.php`, `app/Models/NetworkPost.php`, `app/Models/WebsitePick.php`
  - `app/Enums/PickState.php`
- Modify:
  - `config/smm.php`: add `'websites' => ['dry_run_hosts' => ['moggies.local', 'moggies.inadmin'], 'picture_px' => 600, 'max_bytes' => 409600, 'switch_at' => 3, 'keep' => 30, 'retry_minutes' => [1, 5, 15]]`.
  - `database/seeders/BrandSeeder.php`: firstOrCreate the two websites for `moggies-international`.
  - `app/Models/Brand.php`: add `websites(): HasMany`.
  - `app/Models/Post.php`: add website fillable and casts.
- Test: `tests/Feature/WebsiteModelsTest.php`

**Interfaces:**
- **Produces, tables:**
  - `websites`: `id, brand_id (cascade), name, short_name, address, key text null, key_saved_at, last_test_at, last_test_result text null, timestamps`, unique (`brand_id`, `short_name`).
  - `network_posts`: `id, brand_id (cascade), network (Network value), external_id, permalink, posted_at, kind, caption text null, picture_url text null, post_target_id null (nullOnDelete), twin_of_id null (self, nullOnDelete), gone_at null, website_caption text null, alt null, ai bool null, timestamps`, unique (`network`, `external_id`).
  - `website_picks`: `id, website_id (cascade), network_post_id null (cascade), post_id null (cascade), wanted bool, state, sent_fingerprint null, attempts uint 0, next_attempt_at null, last_error text null, notified bool false, sent_at null, timestamps`, unique (`website_id`, `network_post_id`) and unique (`website_id`, `post_id`).
  - `posts` gets `website_caption text null`, `website_alt string null`, `website_ai bool null`.
- **Produces, enum:** `PickState` (string): `Waiting='waiting'`, `OnSite='on_site'`, `Failed='failed'`, `Removing='removing'`, `Off='off'`.
- **Produces, models:**
  - `Website`: `key` is cast `encrypted` and hidden; `hasKey(): bool`; `host(): string`; `picks(): HasMany`.
  - `NetworkPost`: `brand()`, `target()` (PostTarget), `twin()`, `picks()`; scope `listed()` (`twin_of_id` null and `gone_at` null); `siteId(): string` (`ig-`/`fb-` + external_id); `isReel(): bool` (kind reel or video).
  - `WebsitePick`: `website()`, `networkPost()`, `post()`; casts state to `PickState`.

- [ ] **Step 1: Write the failing tests**
  - `test_seeder_adds_both_websites_without_keys`: after seeding, the brand has `.com` (address `https://moggiesinternational.com`) and `moggies.in` (address `https://moggies.in`), and `hasKey()` is false.
  - `test_site_key_is_encrypted_and_hidden`: set the key to `str_repeat('a',64)`. The raw DB value ≠ the key, and `toArray()` has no `key`.
  - `test_site_id_and_listed_scope`: an IG row gives `ig-1789`. A row with `twin_of_id` set, or with `gone_at` set, is not in `listed()`.
  - `test_seeder_is_rerunnable`: seeding twice still gives 2 websites.
- [ ] **Step 2: Run** `php vendor/bin/phpunit --filter WebsiteModelsTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the migration, enum, models, config and seeder.
- [ ] **Step 4: Run** the same filter, then the full suite. Expected: PASS, and no other test changes.
- [ ] **Step 5: Commit** `feat: websites, live posts and website picks tables`

### Task 2: SiteClient (signing, dry run, plain errors)

**Files:**
- Create: `app/Domain/Websites/SiteClient.php`, `app/Domain/Websites/SiteError.php`
- Test: `tests/Unit/SiteClientTest.php` and `tests/Support/StandInSite.php`. The stand-in is a helper that registers `Http::fake` for a host, checks the signature exactly as `social-receiver.php` does (including the 300 s window), keeps the received posts in memory, and answers like the receiver.

**Interfaces:**
- **Produces, `SiteClient`:**
  - `SiteClient::make(): self`
  - `static signature(string $key, string $ts, string $method, string $route, string $body): string`
  - `list(Website $site): list<string>` (the ids)
  - `put(Website $site, array $body): array`
  - `remove(Website $site, string $id): bool`
  - `allowed(Website $site): bool` (the dry-run rule)
- **Produces, `SiteError extends RuntimeException`:**
  - `::offline(string $host)`, `::fromResponse(int $status, array $json)`, `::dryRun(string $host)`
  - `status(): int`, `keyRefused(): bool` (401), `transient(): bool` (offline, 408, 429, ≥500), `plain(): string`
- **Produces, `StandInSite`:** `StandInSite::fake(string $host, string $key): StandInSite`, `->held(): array<string,array>` (id => body), `->failNext(int $status, string $message = '')`, `->refuseDelete()` (answers 405 to DELETE), `->clockOffset(int $s)`.

- [ ] **Step 1: Write the failing tests**
  - `test_signature_matches_receiver_formula`: compare with a fixed vector. Compute the expected value in the test with `hash_hmac('sha256', "1765000000\nPOST\n/moggies/v1/social-posts\n{\"a\":1}", 'k')`.
  - `test_put_then_list_then_remove_round_trip` against `StandInSite`: `held()` has the id after put, `list()` returns it, and `remove()` returns true and empties it.
  - `test_delete_falls_back_to_override_when_refused`: with `refuseDelete()`, the second request is a POST with header `X-HTTP-Method-Override: DELETE`, and the stand-in accepts it because it is signed as DELETE.
  - `test_wrong_key_is_key_refused_and_plain`: 401 gives `keyRefused()` true, and `plain()` contains "save the key again" and not the key.
  - `test_400_message_is_passed_on`: `failNext(400, 'caption: 1 to 600 characters after hashtags are removed.')` gives a `plain()` that contains that text, with `transient()` false.
  - `test_dry_run_blocks_live_hosts_but_allows_list`: in mode `dry-run` with address `https://moggies.in`, put throws `dryRun`, list works, and no POST is sent (`Http::assertNotSent`). With `http://moggies.inadmin`, put works.
  - `test_offline_is_transient`: a `ConnectionException` gives `transient()` true and plain "Could not reach moggies.in (no connection)."
- [ ] **Step 2: Run** `php vendor/bin/phpunit --filter SiteClientTest`. Expected: FAIL.
- [ ] **Step 3: Implement.** Use `Http::timeout(60)->withBody($json, 'application/json')`. The route string is built once and used for both the URL and the signature. JSON uses `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, and exactly those bytes are signed. Never include the key in messages.
- [ ] **Step 4: Run** the same filter. Expected: PASS.
- [ ] **Step 5: Commit** `feat: signed client for the websites' post receivers`

### Task 3: Websites page (#47)

**Files:**
- Create: `app/Filament/Pages/WebsiteSettings.php` (slug `websites`, label "Websites", `navigationSort` 82, icon `Heroicon::OutlinedGlobeAlt`) and its Blade view, following `LinkedInSettings`.
- Test: `tests/Feature/WebsiteSettingsPageTest.php`

**Interfaces:**
- Consumes: `Website`, `SiteClient::list`, `SiteError::plain`.
- **Produces, page actions** (each takes the `website` id argument):
  - `saveSite` with data `name, short_name, address, key`. A blank key keeps the old one. A key is trimmed, must be at least 32 characters, and sets `key_saved_at`.
  - `testSite`, which stores `last_test_at` and `last_test_result`.

- [ ] **Step 1: Write the failing tests** (the setup copies `LinkedInSettingsPageTest`):
  - `test_lists_both_sites_with_key_state`: shows "No key yet" for each.
  - `test_save_key_encrypts_and_never_shows_it`: after `callAction('saveSite', …key …)`, the page shows "Saved on" and does not show the key.
  - `test_short_key_is_refused`: a 10-character key gives an action error, and nothing is saved.
  - `test_address_must_be_https_or_local_dry_run_host`: `ftp://x` is refused, `http://moggies.local` is accepted, and a trailing slash is stripped.
  - `test_test_button_reports_count_and_failure`: StandInSite with 2 held gives "Key works: the site holds 2 posts from the app". A wrong key gives a result containing "save the key again".
- [ ] **Step 2: Run** `--filter WebsiteSettingsPageTest`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: Websites page with each site's key and a Test button`

### Task 4: NetworkPostSync (read live posts from Meta)

**Files:**
- Create: `app/Domain/Websites/NetworkPostSync.php`, `app/Domain/Websites/PostLink.php`
- Test: `tests/Feature/NetworkPostSyncTest.php`, `tests/Unit/PostLinkTest.php`

**Interfaces:**
- Consumes: `ConnectedAccount` (brand + `Network::Instagram` / `Network::FacebookPage`: `external_id`, `access_token`), `MetaGraph::make()->get()`, `AiLabel::applies(Post)`.
- **Produces:**
  - `NetworkPostSync::make(): self`.
  - `syncBrand(Brand $b): array{new:int, updated:int, gone:int}`. This reads every Instagram page through `paging.cursors.after`, using fields `id,timestamp,caption,media_type,media_product_type,permalink,media_url,thumbnail_url,children{media_url,media_type}`. It reads Facebook `/<page>/posts` with fields `id,created_time,message,permalink_url,full_picture,status_type` and limit 100, following `paging.next` cursors.
  - `syncOne(PostTarget $t): ?NetworkPost`, which reads one published app target by `external_id`.
  - `refreshPicture(NetworkPost $p): void`.
  - `PostLink::key(string $url): ?string`, which returns e.g. `instagram:DfZCsrFuvDj` or `facebook:<path>`. It treats `/p/` and `/reel/` as the same, and ignores `www.`/`m.`, the trailing slash and the query.
- **Rules:**
  - `kind` comes from `media_product_type` REELS → reel. Otherwise `media_type` gives IMAGE → photo, CAROUSEL_ALBUM → carousel, VIDEO → video. Facebook is photo when `full_picture` is set, otherwise text.
  - `picture_url` is the IG `media_url`, or for a carousel the first child's `media_url` (the first IMAGE child, otherwise its `thumbnail_url`), or for a reel or video the `thumbnail_url`. On Facebook it is `full_picture`.
  - `post_target_id` is linked when a `post_targets` row has the same network and `external_id`.
  - A Facebook row whose target's post also has a published Instagram target gets `twin_of_id` = that Instagram row.
  - `ai` is set only when the row is created: `AiLabel::applies($post)` for app posts, false otherwise.
  - A row Meta no longer returns gets `gone_at` = now. This happens only after a complete, successful read; a failed or partial read marks nothing gone.
  - Website columns are never overwritten by a sync.

- [ ] **Step 1: Write the failing tests:**
  - `test_reads_instagram_pages_and_kinds` (two pages: image, carousel, reel): 3 rows, the right kinds, the carousel picture is the first child's URL, and the reel uses `thumbnail_url`.
  - `test_reads_facebook_posts_with_page_token`.
  - `test_links_app_target_and_hides_facebook_twin`: an app post with both targets published gives an IG row with `post_target_id` and an FB row with `twin_of_id` = the IG row id, and only the IG row is in `listed()`.
  - `test_ai_copied_once_and_website_fields_kept`: change the AiLabel answer and the website_caption, then sync again. Both stay unchanged.
  - `test_gone_only_after_complete_read`: the second read without media X sets X `gone_at`. A read failing on page 2 (500) marks nothing gone.
  - `PostLinkTest`: `https://www.instagram.com/reel/DfmcFRfK5gN/` and `https://instagram.com/p/DfmcFRfK5gN?igsh=x` give the same key. A `facebook.com` permalink keeps its path.
- [ ] **Step 2: Run** `--filter "NetworkPostSyncTest|PostLinkTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: read live Instagram and Facebook posts into one list`

### Task 5: SitePicture and the body sent to a site

**Files:**
- Create: `app/Domain/Websites/SitePicture.php`, `app/Domain/Websites/SitePayload.php`
- Test: `tests/Unit/SitePictureTest.php`, `tests/Feature/SitePayloadTest.php`

**Interfaces:**
- **Produces, `SitePicture`:**
  - `SitePicture::fromBytes(string $bytes): string` returns WebP bytes. It centre-crops to a square, resizes to `smm.websites.picture_px`, and steps down in quality as in Global Constraints. It throws `SiteError` with a plain message for unreadable data or a picture that is still too large.
  - `SitePicture::download(string $url): string` uses an Http GET with timeout 60. 403 and 404 throw `SitePictureExpired`, a new exception class in the same file.
- **Produces, `SitePayload`:**
  - `SitePayload::caption(NetworkPost $p): string`. It takes `website_caption` if filled, otherwise `caption`. It removes `#tags` (the same regex as the receiver, `/(^|\s)#[\p{L}\p{N}_]+/u`), collapses whitespace and cuts at a word boundary to ≤600 characters with "…". If the result is empty, it uses "Moggies International on Instagram" (or Facebook).
  - `SitePayload::alt(NetworkPost $p): string` is `alt` if filled, otherwise "Moggies International post: " plus the first sentence of the caption, cut to ≤250 characters.
  - `SitePayload::body(NetworkPost $p, string $webp): array` gives the receiver body. `date` is `posted_at` in Asia/Kolkata.
  - `SitePayload::fingerprint(NetworkPost $p): string` is sha256 of `siteId|network|reel|permalink|date|caption|alt|ai|picture-url-path-without-query`.

- [ ] **Step 1: Write the failing tests:**
  - `test_landscape_jpeg_becomes_600_square_webp`: a GD-made 1600×900 JPEG gives output that starts with `RIFF`, has `WEBP` at offset 8, and `getimagesizefromstring` gives 600×600.
  - `test_noisy_picture_still_under_limit`: random-noise 2000×2000 gives at most 409600 bytes (or a plain "too large" error; assert whichever happens is one of the two, never an oversize result).
  - `test_png_with_transparency_ok`.
  - `test_unreadable_bytes_fail_plainly`.
  - `test_caption_removes_hashtags_and_cuts_at_600` (Review Focus 2) and `test_hashtag_only_caption_falls_back`.
  - `test_date_uses_india_day`: `posted_at` 2026-11-29 20:00 UTC gives `2026-11-30`.
  - `test_fingerprint_ignores_picture_query_but_sees_caption_change`.
- [ ] **Step 2: Run** `--filter "SitePictureTest|SitePayloadTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.** Use `imagecreatefromstring`, `imagecopyresampled` and `imagewebp` into an output buffer. Call `imagepalettetotruecolor` and keep alpha for PNG. Do not call `imagedestroy`, which is deprecated in PHP 8.5.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: the website picture and the post body for a site`

### Task 6: Picks (ticks, details, post picks)

**Files:**
- Create: `app/Domain/Websites/Picks.php`
- Test: `tests/Feature/PicksTest.php`

**Interfaces:**
- **Produces:**
  - `Picks::set(NetworkPost $p, Website $w, bool $wanted, string $by): WebsitePick`.
    - Ticking creates the pick or makes it wanted again, with state Waiting.
    - Unticking a pick that is OnSite (or Failed after it was once on the site, `sent_at` not null) sets state Removing.
    - Unticking any other pick sets state Off.
    - It writes an `Activity::record` with `website.pick` or `website.unpick`.
  - `Picks::setForPost(Post $post, array $websiteIds, string $by): void` stores post picks by `post_id`, wanted for the given ids and unwanted for the rest of the brand's websites.
  - `Picks::details(NetworkPost $p, ?string $caption, ?string $alt, ?bool $ai, string $by): void` saves them. Wanted picks whose fingerprint changed go back to Waiting.
  - `Picks::adopt(Brand $b): int` moves post picks onto the network row once it exists (the IG row, or the FB row when there is no IG target). It copies `posts.website_*` into the row's empty website fields and returns how many picks moved.
  - `Picks::stateLine(NetworkPost|Post $x): string` gives e.g. "On .com ✓ · moggies.in waiting" or "moggies.in failed: <plain>". It returns "Not on a website" when nothing is wanted.

- [ ] **Step 1: Write the failing tests:**
  - `test_nothing_is_ticked_by_default`: the sync creates rows with no picks.
  - `test_tick_untick_states`.
  - `test_untick_after_sent_becomes_removing`.
  - `test_details_change_requeues_only_wanted_sent_picks`.
  - `test_post_picks_adopted_by_instagram_row_not_facebook_twin` (Review Focus 3).
  - `test_website_fields_do_not_reopen_approval`: approve a post, `setForPost` plus website caption, then `Approval::stillApproved()` is still true.
  - `test_state_line_wording`.
- [ ] **Step 2: Run** `--filter PicksTest`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: website ticks and details on live posts and on posts not yet live`

### Task 7: WebsiteSender and `smm:websites:send`

**Files:**
- Create: `app/Domain/Websites/WebsiteSender.php`, `app/Console/Commands/WebsitesSendCommand.php` (signature `smm:websites:send {--compare : also compare with what each site holds}`)
- Test: `tests/Feature/WebsiteSenderTest.php`

**Interfaces:**
- Consumes: Tasks 2 and 4 to 6, and `Notification` (a bell message to `$brand->users`, title "Website post problem", danger), the way `Notifier::notify` does, but without the Windows pop-up.
- **Produces:**
  - `WebsiteSender::make(): self`.
  - `run(?CarbonImmutable $now = null, bool $compare = false): array{sent:int, removed:int, failed:int, skipped:int}`. Per brand: `Picks::adopt` first. Then per website with a key, oldest `posted_at` first.
  - `static hasWork(): bool` is a cheap query: any pick Waiting or Removing, or Failed with `next_attempt_at <= now`, or Failed with a 401 where `website.key_saved_at > updated_at`, or any post pick whose post has a published target.
- **Rules:**
  - **Just-published posts:** before `Picks::adopt`, every post pick whose post has a published target with no `network_posts` row gets `NetworkPostSync::syncOne($target)` (the Instagram target first). If Instagram doesn't return it yet, the pick stays waiting and nothing fails.
  - The switch-over gate, retries, 401 handling and dry run follow Global Constraints.
  - **Gone posts:** a network post with `gone_at` and wanted picks gets its picks set to Removing and wanted=false. One bell message is sent: "<Network> post of <date> was deleted, so it was taken off <sites>."
  - **Compare** (`--compare`): `list()` per site. An id the site holds that matches `^(ig|fb)-` and belongs to a pick that is Off, or to no pick, is removed. A pick that is OnSite but missing from the list goes back to Waiting.
  - Use a cache lock `smm-websites-send` so two passes never overlap. A second pass exits at once with skipped=0.

- [ ] **Step 1: Write the failing tests** (StandInSite for `moggies.local`, with `publish_mode` set to `dry-run`):
  - `test_sends_wanted_picks_oldest_first_and_marks_on_site`.
  - `test_switch_over_gate_holds_all_until_every_picture_ready`: one of 4 picture downloads fails. Nothing is sent, all 4 are Failed with the reason, and the next pass after the fix sends all 4 in one run.
  - `test_after_switch_single_sends_go_alone`: the site already holds 3, so a new pick is sent alone.
  - `test_expired_picture_refreshes_once_then_sends` (Review Focus 1): the first download gives 403. The test checks the single-media Graph GET, then the second download, then the send.
  - `test_transient_failure_retries_1_5_15_then_waits_for_daily`.
  - `test_401_stops_until_key_saved_again` (Review Focus 5).
  - `test_untick_removes_and_override_used_when_delete_refused`.
  - `test_gone_post_is_taken_off_with_one_bell_message`.
  - `test_compare_removes_stale_app_ids_and_resends_missing` (Review Focus 4): the site holds `ig-OLD` (no pick), `custom-1` (not app pattern) and lacks an OnSite pick. Result: `ig-OLD` removed, `custom-1` kept, the missing one sent.
  - `test_dry_run_live_host_fails_plainly_and_sends_nothing`.
  - `test_unchanged_on_site_pick_is_not_resent`.
  - `test_has_work_is_false_when_all_settled`.
  - `test_just_published_app_post_is_read_and_sent`: a post pick plus a published IG target with no row gives a single-media GET, then the row is created, adopted and sent in the same run. If the GET returns 404, the pick stays Waiting with no failure.
- [ ] **Step 2: Run** `--filter WebsiteSenderTest`. Expected: FAIL.
- [ ] **Step 3: Implement.** Before sending, refresh the picture for every pick due in the gate pass (`SitePicture::download` + `fromBytes`), keeping results in memory only.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: send picked posts to the websites, with removal, retries and a daily compare`

### Task 8: Daily run and the open app

**Files:**
- Modify: `app/Console/Commands/DailyCommand.php`. After 'Publisher', add the job 'Website posts: read from Meta' (`NetworkPostSync::make()->syncBrand` for each brand with Meta connected). After 'Account check', add 'Website posts: send' (`smm:websites:send --compare`).
- Modify: `app/Console/Commands/ServeCommand.php`. In the loop, keep a `$websites` Process the same way as `$publisher`: start `smm:websites:send --no-interaction` when `WebsiteSender::hasWork()` is true, it is not running, and at least 60 s have passed. Wait for it before stopping.
- Test: `tests/Feature/DailyCommandTest.php` (extend), `tests/Unit/ServeWebsitesTest.php`

**Interfaces:**
- Consumes: `NetworkPostSync::syncBrand`, `WebsiteSender::hasWork`, `smm:websites:send`.
- Produces: no new names.

- [ ] **Step 1: Write the failing tests:**
  - `test_daily_runs_website_read_then_send_with_compare`: the order is checked through recorded command calls or Activity.
  - `test_daily_website_failure_does_not_stop_backup` (Meta 500).
  - For serve: extract the start rule as `ServeCommand::shouldStartWebsites(bool $hasWork, bool $running, int $lastStart, int $now): bool` and unit-test its four cases.
- [ ] **Step 2: Run** `--filter "DailyCommandTest|ServeWebsitesTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the filter, then the full suite. Expected: PASS.
- [ ] **Step 5: Commit** `feat: website posts in the 09:00 run and while the app is open`

### Task 9: Screens: Website posts list, post page and composer

**Files:**
- Create: `app/Filament/Resources/NetworkPosts/NetworkPostResource.php` (label "Website posts", `navigationSort` 11, icon `Heroicon::OutlinedGlobeAlt`; scoped to the tenant brand; query `listed()`, newest first), with `Pages/ListNetworkPosts.php`.
- Modify: `app/Filament/Resources/Posts/Pages/EditPost.php`: header action `showOnWebsite`, available in every post state.
- Modify: `app/Filament/Resources/Posts/Schemas/PostForm.php`: on create only, a "Show on website" section with the same fields.
- Modify: `app/Filament/Resources/Posts/Pages/CreatePost.php`: `afterCreate` calls `Picks::setForPost`.
- Modify: `resources/views/filament/posts/sending.blade.php`: add the `Picks::stateLine($post)` line.
- Test: `tests/Feature/WebsitePostsScreenTest.php`

**Interfaces:**
- Consumes: `Picks::*`, `NetworkPostSync::syncBrand`, `WebsiteSender::run`.
- **Produces, list columns:**
  - a thumbnail (`picture_url`, lazy);
  - the date in IST;
  - network and kind, with the badge "made in the app" when `post_target_id` is set;
  - the first line of the caption;
  - one `ToggleColumn`-like action column per website of the brand, whose state calls `Picks::set`;
  - "On the websites" (`stateLine`).
- **Produces, filters:** network, made in the app, ticked for <site>.
- **Produces, row action** `websiteDetails`: caption (prefilled with `SitePayload::caption`), alt (prefilled with `SitePayload::alt`), ai, which calls `Picks::details`.
- **Produces, header actions:** `refreshFromMeta` (sync and report the counts) and `sendNow` (`WebsiteSender::run` and report the counts).
- **Produces, rules and notes:**
  - A row with no `picture_url` shows "no picture from Meta" and its ticks are disabled.
  - When a site has more than `smm.websites.keep` wanted picks, a note above the table says "The site keeps the newest 30."
  - **Post page action `showOnWebsite`:** a checkbox list of websites plus caption, alt and ai. It calls `Picks::setForPost` and stores `posts.website_*`. If the post already has a network row, it uses `Picks::set` and `Picks::details` on that row instead.

- [ ] **Step 1: Write the failing tests:**
  - `test_list_shows_only_listed_rows_of_this_brand` (hides the FB twin and other brands; check with a real GET, because Filament tenancy scope boots per request).
  - `test_toggling_a_site_creates_waiting_pick`.
  - `test_details_action_prefills_cleaned_caption`.
  - `test_row_without_picture_cannot_be_ticked`.
  - `test_over_30_note_shown`.
  - `test_post_page_action_works_on_published_post_without_reopening_approval`.
  - `test_composer_section_saves_post_picks`.
- [ ] **Step 2: Run** `--filter WebsitePostsScreenTest`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the filter, then the full suite. Expected: PASS.
- [ ] **Step 5: Commit** `feat: Website posts screen and Show on website on posts`

### Task 10: Import today's hand-made picks

**Files:**
- Create: `app/Console/Commands/WebsitesImportPicksCommand.php` (signature `smm:websites:import-picks {file} {--brand=moggies-international}`).
- Create: `docs/website-picks-2026-11-22.json`. Claude builds it from the **merged** hand lists:
  - .com: `git show origin/main:public/wp-content/mu-plugins/moggies-site/social-posts.php` in `C:\Users\pravi\Local Sites\moggies\app`, the `POSTS` constant, 4 entries;
  - moggies.in: the theme's `parts/social-posts.php` in `C:\Users\pravi\Local Sites\moggies-in\app` (`git show origin/main:…`), 6 entries.
  - Shape: `[{"link","sites":[".com"|"moggies.in"],"caption","alt","ai"}]`, with posts shown on both sites merged into one entry. Copy captions and alt text exactly.
- Test: `tests/Feature/ImportPicksTest.php`

**Interfaces:**
- Consumes: `PostLink::key`, `Picks::set`, `Picks::details`.
- **Produces:**
  - The command prints one line per entry: "matched ig-… for .com, moggies.in" or "NOT FOUND <link>".
  - If any entry for a site is not found, no picks are made for that site, and the command prints "Nothing picked for <site>: run Refresh from Meta, then import again." It exits with code 1 in that case, otherwise 0.
  - Re-running changes nothing on the second run.
- **Data check (not a test):** after writing the JSON, confirm the counts are 4 for .com and 6 for moggies.in, and that every link is an instagram.com link.

- [ ] **Step 1: Write the failing tests:**
  - `test_matches_by_short_code_and_sets_details`.
  - `test_reel_and_p_links_match_same_post`.
  - `test_missing_link_blocks_only_that_site`.
  - `test_rerun_is_idempotent`.
  - `test_shipped_file_is_valid`: it parses `docs/website-picks-2026-11-22.json`. The counts per site are 4 and 6, every caption is 1 to 600 characters, and every alt is 1 to 250 characters.
- [ ] **Step 2: Run** `--filter ImportPicksTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the command and write the JSON file.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: bring in the picks the websites show today`

### Task 11: Docs, doctor line, and the end-to-end check in Dev

**Files:**
- Modify: `docs/DEVELOPMENT_LOG.md` (new top entry "SM-012 — Website posts (6 Dec 2026)" in the SM-011 entry's format: Tracker, What changed, Checks, Where).
- Modify: `docs/HOW_TO_USE.html`: a "Website posts" section covering:
  - saving each site's key from WordPress > Settings > Social posts, and Test;
  - ticking on the Website posts page or on a post;
  - the website caption, picture description and AI tick;
  - what the per-site states mean;
  - that the first sends switch each site from its hand-made list;
  - that the test copy only sends to the local sites.
  Also update its date and its "Where we are" text.
- Modify: `app/Console/Commands/DoctorCommand.php`: one line per website, "<short> key saved / no key yet".
- Create: `docs/superpowers/plans/2026-12-06-sm-012-decisions.md` for the calls made while building and the minors left for later.
- Test: extend `tests/Feature/DoctorCommandTest.php`.

- [ ] **Step 1: Failing doctor test**, then implement it, then run it until it passes.
- [ ] **Step 2: End-to-end in Dev** (dry run, real Meta reads, local sites only):
  1. `php artisan migrate` and `db:seed --class=BrandSeeder` on DevData.
  2. Refresh from Meta. Expect about 49 Instagram and about 4 Facebook rows.
  3. Import the picks file. Expect all 10 matched.
  4. Save the key of `http://moggies.local` (from its WordPress settings; the owner or Claude reads it from the local DB) as the `.com` address for the run.
  5. Send now. Then check the local site's home page shows the same 4 posts in the same order as live.
  6. Restore the `.com` address to `https://moggiesinternational.com` afterwards.
  7. Do the same for `http://moggies.inadmin`, if its local copy has MI-055.
  8. Clean up the test browsers afterwards.
- [ ] **Step 3: Full suite.** Expected: everything green. Record the count in the log.
- [ ] **Step 4: Commit** `docs: SM-012 log, how-to-use and decisions`

## After merge (owner's OK at each step)

Follow spec §9:
1. Update App (pull, `composer install --no-dev`, migrate, `db:seed --class=BrandSeeder`, `optimize:clear`, `smm:doctor`).
2. The owner saves both keys and presses Test.
3. Refresh from Meta in App, then import the picks.
4. Send now.
5. Claude checks both live home pages, uncached: the same posts in the same order, and the pictures load.
6. Records:
   - SMM tracker #47 to #51 done, plus a How-to card.
   - Website Tracker #124/#126 and Moggies.in #56 done.
   - The repo logs.
   - The local copies and the Tracker Summary.
