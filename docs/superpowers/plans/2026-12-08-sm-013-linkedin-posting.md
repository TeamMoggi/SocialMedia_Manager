# SM-013 LinkedIn posting Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every post can carry a LinkedIn version (text, one photo, a PDF document made from the post's photos, or a video). It is approved on its own when added to an approved post, and sent to the company page at the post's time with the publisher's retries, Missed list, pop-ups and wake-ups, never twice.

**Architecture:** LinkedIn is a third `post_targets` network that works like Instagram: prepare (upload and wait for `AVAILABLE`) at the lead time, publish (`POST /rest/posts`) at the time. A new `LinkedInSender` does the network work through new `LinkedInApi` methods. `LittleText` escapes the text, `LinkedInDocument` makes the PDF, and `Approval` gains a separate LinkedIn fingerprint stored on the LinkedIn target.

**Tech Stack:** Laravel 13, Filament 5, SQLite, PHPUnit (`php artisan test`), Laravel `Http::fake` for LinkedIn, one new package for the PDF (`setasign/fpdf`).

**Spec:** `docs/superpowers/specs/2026-12-08-sm-013-linkedin-posting-design.md` (approved 8 Dec 2026). Read it, with section 7.10, before every task.

## Global Constraints

- Work only in `D:\Pravin\Moggi\SocialMedia_Manager\Dev`, branch `feat/sm-013-linkedin-posting`. Never touch `App`, `Data` or `Library-Posts`.
- LinkedIn REST: base `config('smm.linkedin.rest_url')`, headers `LinkedIn-Version: config('smm.linkedin.version')` (`202611`) and `X-Restli-Protocol-Version: 2.0.0`, bearer = the `linkedin_org` connected account's `access_token`. Author = `urn:li:organization:{account external_id}`.
- Post body: `author`, `commentary`, `visibility: PUBLIC`, `distribution: {feedDistribution: MAIN_FEED, targetEntities: [], thirdPartyDistributionChannels: []}`, `lifecycleState: PUBLISHED`, `isReshareDisabledByAuthor: false`, plus `content.media {id}` (photo, video) or `{id, title}` (document). The URN is in the `x-restli-id` header of the 201. Permalink = `https://www.linkedin.com/feed/update/{urn}/`.
- Limits: text ≤ 3000 characters **after escaping** (red), amber above 2800; document 1–300 photos, no video, PDF < 100 MB, title required ≤ 100 characters; photo exactly 1 JPG/PNG < 36,152,320 pixels; video exactly 1 MP4, 3 s–30 min, 75 KB–500 MB.
- Little text reserved characters, each escaped with a backslash: `| { } @ [ ] ( ) < > # \ * _ ~`. A `#Word` hashtag (a `#` at the start or after whitespace, followed by letters, digits or `_`) becomes `{hashtag|\#|Word}`.
- Never twice: save `work.publish_started_at` before `POST /rest/posts`. After an unclear end (offline, timeout, 5xx), read back the 10 newest page posts before sending again. Match normalised text, created between `publish_started_at − 1 min` and `+30 min`. If nothing matches, wait 60 s, read once more, and only then send again. If a read-back fails, it is a `TemporaryFailure`.
- Dev: the publisher makes no LinkedIn call (`dryRun`). `LinkedInApi::createPost` throws `PublishBlocked` unless the mode is `live` (`PublishGuard::effectiveMode`). Uploads are allowed in Test send in both copies.
- No secret (key, Client Secret) in any message, log, activity record or exception text.
- Each task ends with the whole suite green: `php artisan test` (502 tests on main). The owner approves commits. Commit per task on the branch; push only when asked.
- Plain, short user-facing wording in the app's style (see `LinkedInError::plain()`).

## Review Focus

1. **Text with reserved characters** (P08: `(JNPT)`, quotes, `#Hashtags`, Devanagari, emoji): it must arrive unchanged. Test in Task 1 (`p08_text_escapes_exactly`).
2. **LinkedIn version added to an approved post that already has a Facebook copy handed over:** Facebook stays `HandedToFacebook`, and the post stays `Approved`. Test in Task 4 (`adding_linkedin_to_approved_post_keeps_facebook_handed_over`).
3. **Publish answer lost after LinkedIn created the post:** there is exactly one post, and the version is adopted on the second read-back. Test in Task 6 (`lost_answer_adopts_post_found_on_second_read_back`).
4. **LinkedIn key ends before the post time** (25 Jan 2027): amber at approval, a permanent failure with a pop-up at prepare, never a silent miss. Tests in Task 4 (`key_ending_before_post_time_warns`) and Task 6 (`prepare_fails_when_key_ends_before_post_time`).
5. **Post moved weeks ahead after prepare:** a stale asset is re-checked and prepared again. Test in Task 6 (`stale_asset_is_prepared_again`).

---

### Task 1: LinkedIn text (escaping, hashtags, AI line)

**Files:**
- Create: `app/Domain/LinkedIn/LittleText.php`
- Modify: `app/Domain/Posts/CaptionBuilder.php` (the AI line also for `Network::LinkedInOrganization`)
- Test: new `tests/Unit/LittleTextTest.php`, `tests/Feature/ApprovalTest.php` (AI line)

**Interfaces:**
- Produces:
  - `LittleText::escape(string $plain): string` (reserved characters escaped, `#Word` → `{hashtag|\#|Word}`).
  - `LittleText::normalise(string $text): string`. It undoes escapes and hashtag templates, turns `\r\n` into `\n` and trims. It is used to compare read-back text: `normalise(escape($x)) === normalise($x)`.

- [ ] **Step 1: Write the failing tests** in `LittleTextTest`:
  - `escapes_every_reserved_character`: `escape('a|b{c}d@e[f]g(h)i<j>k\\l*m_n~o')` === `'a\|b\{c\}d\@e\[f\]g\(h\)i\<j\>k\\\\l\*m\_n\~o'`.
  - `hashtag_becomes_template`: `escape('Hi #Raisins and #MoggiesInternational')` === `'Hi {hashtag|\#|Raisins} and {hashtag|\#|MoggiesInternational}'`.
  - `lone_hash_is_escaped`: `escape('No. # 5')` === `'No. \# 5'`.
  - `p08_text_escapes_exactly`: the approved text from `D:\Pravin\Moggi\SocialMedia_Manager\AI Instagram\posts\P08-ordering-raisins\linkedin.txt` (copy it into a fixture under `tests/Fixtures/linkedin/p08.txt`). Assert that `(JNPT)` → `\(JNPT\)`, the 5 hashtags are templates, the quotes and full stops are unchanged, and `normalise(escape($text)) === normalise($text)`.
  - `p01_text_round_trips` (fixture `p01.txt`).
  - `devanagari_and_emoji_unchanged`.
- In `ApprovalTest`, add `linkedin_caption_gets_ai_line_when_ai_applies`.
- [ ] **Step 2: Run** `php artisan test --filter="LittleTextTest|ApprovalTest"`. Expected: FAIL.
- [ ] **Step 3: Implement** with a single pass over the string: the hashtag regex first (`(?<=^|\s)#([\p{L}\p{N}_]+)`), escapes elsewhere. Quote LinkedIn's "Little Text Format" grammar escapes in the class doc comment.
- [ ] **Step 4: Run** the filter, then `php artisan test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(sm-013): LinkedIn text escaping and hashtags`.

### Task 2: LinkedIn post kinds, columns and media rules

**Files:**
- Create: `database/migrations/2026_12_08_100000_add_linkedin_columns_to_post_targets.php`
- Modify: `app/Enums/PostType.php`, `app/Models/PostTarget.php` (fillable, casts), `app/Domain/Posts/MediaRules.php`
- Test: `tests/Unit/MediaRulesTest.php`, `tests/Feature/PublishingSchemaTest.php`, new `tests/Unit/PostTypeTest.php`

**Interfaces:**
- Produces:
  - `PostType::LinkedInText` = `'linkedin_text'`, `LinkedInPhoto` = `'linkedin_photo'`, `LinkedInDocument` = `'linkedin_document'`, `LinkedInVideo` = `'linkedin_video'`. Labels: "Text", "Photo", "Document (the photos as swipeable pages)", "Video".
  - `PostType::network()` maps by prefix.
  - `PostType::isLinkedIn(): bool`.
  - New `post_targets` columns: `title` (string, nullable), `approved_fingerprint` (string, nullable), `approved_at` (timestamp, nullable, cast `immutable_datetime`), `approved_by` (string, nullable).
  - `MediaRules::check(PostType $type, array $files, string $caption, ?string $link = null, ?string $title = null)`. The new `$title` comes last, so existing callers are unchanged.

- [ ] **Step 1: Write the failing tests**
  - `PostTypeTest::linkedin_kinds_map_to_linkedin_network`: each `linkedin_*` → `Network::LinkedInOrganization`; `forNetwork(LinkedInOrganization)` returns exactly the 4 labels.
  - `MediaRulesTest`:
    - `linkedin_text_needs_text_and_no_media`
    - `linkedin_photo_needs_exactly_one_photo`
    - `linkedin_document_needs_1_to_300_photos_and_title` (blocks on 0 photos, 301 photos, any video, an empty title, a 101-character title)
    - `linkedin_video_limits` (blocks under 3 s, over 1800 s, under 75 KB, over 500 MB, not MP4)
    - `linkedin_text_over_3000_after_escaping_blocks` (2,950 plain characters + 60 parentheses = over 3000 after escaping → block)
    - `linkedin_text_over_2800_warns`
  - `PublishingSchemaTest::post_targets_has_linkedin_columns`: the 4 columns exist.
- [ ] **Step 2: Run** `php artisan test --filter="PostTypeTest|MediaRulesTest|PublishingSchemaTest"`. Expected: FAIL.
- [ ] **Step 3: Implement** the enum cases, the migration, the model changes and the `MediaRules` branches for `linkedin_*`. The 3000-character check counts `LittleText::escape($caption)` (Task 1).
- [ ] **Step 4: Run** the same filter, then `php artisan test`. Expected: all PASS.
- [ ] **Step 5: Commit** `feat(sm-013): LinkedIn post kinds, columns and media rules`.

### Task 3: The document (PDF from the post's photos)

**Files:**
- Modify: `composer.json`, `composer.lock` (`composer require setasign/fpdf:^1.8`)
- Create: `app/Domain/LinkedIn/LinkedInDocument.php`
- Test: new `tests/Feature/LinkedInDocumentTest.php`

**Interfaces:**
- Produces: `LinkedInDocument::for(Post $post): string`, the absolute path of `<data>/media/posts/<id>/linkedin-<first 8 of media hash>.pdf`.
  - The media hash is the sha256 of the ordered `[media_item_id, hash]` list, the same as in `Approval::fingerprint`.
  - The file is made only if it is missing. Other `linkedin-*.pdf` files in that folder are deleted.
  - `LinkedInDocument::fileName(string $title): string`: the title made safe (letters, digits, spaces, `-_.`), at most 100 characters, plus `.pdf`.

- [ ] **Step 1: Write the failing tests:**
  - `makes_one_page_per_photo_in_order`: 3 JPEG fixtures of 1080×1350 (GD-made in the test). The PDF has 3 pages (count `/Type /Page` objects), and the first page's MediaBox ratio is 1080:1350 within 0.5%.
  - `reuses_existing_pdf_when_media_unchanged` (the mtime is unchanged on a second call).
  - `rebuilds_and_deletes_old_pdf_when_media_change`.
  - `file_name_is_safe`: `fileName('Ordering raisins: 4 steps / P08')` === `'Ordering raisins 4 steps P08.pdf'`.
- [ ] **Step 2: Run** `php artisan test --filter=LinkedInDocumentTest`. Expected: FAIL.
- [ ] **Step 3: Implement.** One FPDF page per photo, page size = the photo's pixel size at 72 dpi (points = pixels × 0.75), the image placed edge to edge. Post photos are JPEG copies (SM-009); if a PNG is met, convert it through GD to a temporary JPEG.
- [ ] **Step 4: Run** the filter, then `php artisan test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(sm-013): LinkedIn document made from the post's photos`, including composer files. Note the package and its licence for the decisions file (Task 10).

### Task 4: Approval with a separate LinkedIn fingerprint

**Files:**
- Modify: `app/Domain/Posts/Approval.php`
- Test: `tests/Feature/ApprovalTest.php`, `tests/Feature/PublishingApprovalTest.php`

**Interfaces:**
- Consumes: Task 2 columns, Task 1 `LittleText`, `CaptionBuilder`.
- Produces:
  - `fingerprint(Post $post): string`: as today, but the LinkedIn target is left out.
  - `linkedInFingerprint(Post $post): ?string`: null without a LinkedIn target. It hashes `[media list, AiLabel::applies, type, caption, title, CaptionBuilder::for($target)]`.
  - `linkedInApproved(PostTarget $target): bool`: `stillApproved($post)` and a stored `approved_fingerprint` that `hash_equals` the current `linkedInFingerprint`.
  - `approveLinkedIn(Post $post, array $ticked, string $by): void`. It needs the post `Approved`, every brand rule ticked and no LinkedIn-prefixed blocking problem. It stores the target's `approved_fingerprint`, `approved_at` and `approved_by`, records the activity "LinkedIn version approved" and calls `WakeTasks::sync()`. Otherwise it throws `ApprovalRefused`.
  - `approve()` also stamps the LinkedIn target when one exists.
  - `withdraw()` also clears the LinkedIn target's three approval columns and releases it.
  - `reopenIfChanged()` returns true in two cases. If the post fingerprint changed, it withdraws as today. If only the LinkedIn fingerprint changed while LinkedIn was approved, it clears the LinkedIn approval, releases only that target and records "LinkedIn version changed, waiting for approval".
  - `problems()`:
    - "Choose at least one network." replaces the Facebook/Instagram message.
    - `prefix(LinkedInOrganization)` = `'LinkedIn: '`.
    - Not connected → "LinkedIn: connect LinkedIn on the LinkedIn page first." (block).
    - The connected account's `token_expires_at` is before `scheduled_at` → "LinkedIn: the LinkedIn key ends on {j M Y}, before this post: reconnect LinkedIn first." (warning, not a block).
    - `MediaRules::check` gets the target's `title`.

- [ ] **Step 1: Write the failing tests:**
  - `adding_linkedin_to_approved_post_keeps_facebook_handed_over`: an approved post with a Facebook target in `HandedToFacebook` (`work.fb_held` set). Add a LinkedIn target, then call `reopenIfChanged`. Assert the post is still `Approved`, Facebook is still `HandedToFacebook` with its `fb_held`, and `linkedInApproved` is false.
  - `approve_linkedin_stamps_only_linkedin`.
  - `changing_linkedin_text_reopens_only_linkedin`.
  - `changing_media_withdraws_whole_post_including_linkedin`.
  - `approving_post_also_approves_linkedin_present`.
  - `linkedin_only_post_can_be_approved`.
  - `key_ending_before_post_time_warns` (warning, does not block).
  - `linkedin_not_connected_blocks`.
- [ ] **Step 2: Run** `php artisan test --filter="ApprovalTest|PublishingApprovalTest"`. Expected: FAIL.
- [ ] **Step 3: Implement** the methods above. Keep `stillApproved()` as the Facebook and Instagram gate.
- [ ] **Step 4: Run** the filter, then `php artisan test`. Expected: PASS. Existing approval tests must stay green unchanged, apart from the "Choose…" wording.
- [ ] **Step 5: Commit** `feat(sm-013): the LinkedIn version is approved on its own`.

### Task 5: LinkedIn API calls for posting

**Files:**
- Modify: `app/Domain/LinkedIn/LinkedInApi.php`
- Test: `tests/Unit/LinkedInApiTest.php`

**Interfaces:**
- Produces (all with `#[\SensitiveParameter] string $key`; errors as `LinkedInError`):
  - `initializeUpload(string $kind, string $ownerUrn, string $key): array{uploadUrl: string, urn: string}`, where `$kind` is `'images'` or `'documents'`.
  - `putFile(string $uploadUrl, string $path, string $key): void`.
  - `initializeVideoUpload(string $ownerUrn, int $bytes, string $key): array{urn: string, token: string, parts: list<array{url: string, first: int, last: int}>}`.
  - `putPart(string $url, string $bytes, string $key): string`: returns the `etag` header and throws if it is missing.
  - `finalizeVideoUpload(string $urn, string $token, array $etags, string $key): void`.
  - `assetStatus(string $urn, string $key): string`: GET on `images|documents|videos/{encoded urn}`, returning the status or `'MISSING'` on 404.
  - `createPost(array $body, string $key): string`: returns the URN from `x-restli-id`. It throws `PublishBlocked` when the mode passed in the constructor is not `live`.
  - `recentPosts(string $authorUrn, string $key): list<array{urn: string, text: string, createdAt: CarbonImmutable}>`: the FINDER `q=author`, `count=10`, `sortBy=CREATED`, header `X-RestLi-Method: FINDER`.
  - The constructor gains `string $mode = 'dry-run'`. `make()` passes `PublishGuard::effectiveMode(config('smm.publish_mode'), base_path())`.

- [ ] **Step 1: Write the failing tests** (`Http::fake`, assert the URLs, headers and bodies):
  - `initialize_image_upload_sends_org_owner`
  - `put_file_uses_upload_url_with_bearer`
  - `video_upload_returns_parts_and_finalize_sends_etags_in_order`
  - `asset_status_missing_on_404`
  - `create_post_returns_urn_from_header`
  - `create_post_blocked_in_dry_run`
  - `recent_posts_uses_finder_header_and_parses_created_at`
  - `429_and_500_are_transient_401_needs_reconnect`
  - `key_never_in_exception_message`
- [ ] **Step 2: Run** `php artisan test --filter=LinkedInApiTest`. Expected: FAIL.
- [ ] **Step 3: Implement** with the existing `client()`, `decode()` and header code. Uploads to `uploadUrl` use a bearer and the raw body with `Content-Type: application/octet-stream`.
- [ ] **Step 4: Run** the filter, then `php artisan test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(sm-013): LinkedIn upload, post and read-back calls`.

### Task 6: LinkedInSender (prepare, publish, never twice)

**Files:**
- Create: `app/Domain/Publishing/LinkedInSender.php`
- Test: new `tests/Feature/LinkedInSenderTest.php`

**Interfaces:**
- Consumes: Tasks 1–5.
- Produces `final class LinkedInSender`, constructed with `(LinkedInApi $api, ?Closure $sleep = null)`:
  - `setGate(?Closure $gate): void`.
  - `prepare(PostTarget $target): void`:
    1. Check the key. If `token_expires_at` is before `scheduled_at`, throw `LinkedInError` (permanent, 401-like plain text "the LinkedIn key ends before this post: press Reconnect LinkedIn").
    2. Upload by kind (photo: the first media; document: `LinkedInDocument::for`; video: parts; text: no upload).
    3. Poll every 10 s up to 180 s (600 s for video). `PROCESSING_FAILED` → permanent `RuntimeException` with LinkedIn's reason. A timeout → `TemporaryFailure`.
    4. Store `work.li_asset` (URN or null for text) and `work.li_ready_fp` (= current `linkedInFingerprint`). Set state `Queued`.
  - `prepared(PostTarget $target): bool`: `work.li_ready_fp` equals the current `linkedInFingerprint`.
  - `publish(PostTarget $target): void`:
    1. If `publish_started_at` is set without `external_id`, adopt-or-wait (read-back rule in Global Constraints) and stop.
    2. Re-check `assetStatus`. If not `AVAILABLE`, clear `li_ready_fp` and throw `TemporaryFailure('LinkedIn no longer has the uploaded file: preparing it again.')`.
    3. The gate, then save `publish_started_at`, then `createPost`. A document's `content.media.title` is `LinkedInDocument::fileName($target->title)` (spec §7.4). A refusal with an HTTP status (4xx other than 429) clears `publish_started_at`.
    4. On success, store `external_id`, `permalink`, `published_at`, state `Published`, and remove `publish_started_at`.
  - `abandon(PostTarget $target): void`: clears `li_asset`, `li_ready_fp` and `publish_started_at`, and sets `Waiting` unless `Published`. Nothing at LinkedIn is deleted.

- [ ] **Step 1: Write the failing tests:**
  - `prepare_document_uploads_pdf_and_waits_until_available` (status PROCESSING then AVAILABLE, the fake sleep is called)
  - `prepare_text_needs_no_upload`
  - `prepare_fails_when_key_ends_before_post_time`
  - `processing_failed_is_permanent`
  - `publish_sends_escaped_text_and_document_title`
  - `lost_answer_adopts_post_found_on_second_read_back` (the first publish times out; the read-back is empty, then after 60 s shows the post; exactly one `POST /rest/posts`)
  - `old_post_with_same_text_is_not_adopted` (created 2 hours before `publish_started_at`)
  - `refusal_clears_started_so_retry_may_send`
  - `stale_asset_is_prepared_again`
  - `gate_false_cancels_before_post`
- [ ] **Step 2: Run** `php artisan test --filter=LinkedInSenderTest`. Expected: FAIL.
- [ ] **Step 3: Implement,** following `InstagramSender`'s structure (`requireLive` → `PublishBlocked` when the API mode is not live, `TargetAccount::for`, `finish`).
- [ ] **Step 4: Run** the filter, then `php artisan test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(sm-013): LinkedIn sender, prepared ahead and never posted twice`.

### Task 7: Publisher, planner and wake-ups know LinkedIn

**Files:**
- Modify: `app/Domain/Publishing/Action.php`, `TargetPlanner.php`, `Publisher.php`, `WakeTasks.php`, `TargetCleanup.php`, `app/Providers/*` (if the publisher is bound there)
- Test: `tests/Feature/TargetPlannerTest.php`, `PublisherTest.php`, `WakeTasksTest.php`, `PublishEndToEndTest.php`

**Interfaces:**
- Consumes: `LinkedInSender` (Task 6), `Approval::linkedInApproved` (Task 4).
- Produces:
  - `Action::PrepareLinkedIn` = `'prepare_linkedin'` and `Action::PublishLinkedIn` = `'publish_linkedin'`, with labels "prepare LinkedIn" and "publish to LinkedIn".
  - `TargetPlanner`: LinkedIn branches mirror Instagram's. "Prepared" for LinkedIn means a filled `work.li_ready_fp`. `leadMinutes` is heavy for `LinkedInDocument` and `LinkedInVideo`.
  - `Publisher` gets a `?LinkedInSender $linkedin` constructor parameter (`make()` builds it from `LinkedInApi::make()`). Its gate is `stillApproved && linkedInApproved`.
  - In `process()`: after the `stillApproved` check, a LinkedIn target whose `linkedInApproved` is false returns quietly (after `abandon` if `Queued`). No withdrawal of the post.
  - `failure()` treats `LinkedInError` like `MetaError` (`transient()`, `plain()`). A 401 gets the reconnect text.
  - `markLate`, `giveUp`, `reset`, `CatchUp` and `takeBack` call `linkedin->abandon` for LinkedIn targets.
  - `WakeTasks::times()` adds the lead time for waiting LinkedIn targets, as for Instagram.
  - `TargetCleanup::release` and `moved` treat LinkedIn as having nothing public to take back. `release` calls `abandon`; `moved` keeps the asset.

- [ ] **Step 1: Write the failing tests:**
  - Planner: `linkedin_prepares_at_lead_and_publishes_at_time`, `linkedin_document_uses_heavy_lead`.
  - Publisher: `unapproved_linkedin_version_is_skipped_without_touching_post`, `linkedin_transient_error_retries_1_4_10`, `linkedin_401_is_permanent_with_reconnect_popup`, `linkedin_missed_after_3_days`, `dry_run_records_would_publish_to_linkedin_and_calls_nothing` (`Http::assertNothingSent`).
  - Wake tasks: `linkedin_adds_lead_and_post_time`.
  - End to end: `approved_post_with_all_three_networks_publishes_each_once`.
- [ ] **Step 2: Run** `php artisan test --filter="TargetPlannerTest|PublisherTest|WakeTasksTest|PublishEndToEndTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the filter, then `php artisan test`. Expected: PASS, with every existing publisher test unchanged.
- [ ] **Step 5: Commit** `feat(sm-013): the publisher sends LinkedIn versions`.

### Task 8: Writing and approving the LinkedIn version on screen

**Files:**
- Modify: `app/Filament/Resources/Posts/Schemas/PostForm.php`, `Pages/EditPost.php`, `Pages/CreatePost.php`, `PostResource.php` (list badge), `app/Filament/Pages/Calendar.php` (title suffix), `app/Filament/Pages/MissedPosts.php` (LinkedIn gate)
- Test: `tests/Feature/ComposerTest.php`, `CalendarTest.php`, `MissedPostsPageTest.php`

**Interfaces:**
- Consumes: Task 2 (kinds, `title`), Task 4 (`approveLinkedIn`, `linkedInApproved`, problems), Task 3 (`LinkedInDocument` only for the page count).
- Produces:
  - A "LinkedIn" section after Instagram with these fields:
    - `li_on` (toggle "Post on the LinkedIn company page"; disabled with the helper line "Connect LinkedIn on the LinkedIn page first" when not connected)
    - `li_type` (default: Document if ≥ 2 photos, Photo if 1 photo, Video if 1 video, else Text)
    - `li_caption` ("LinkedIn text (empty = the main caption)", with a live character count after escaping)
    - `li_title` ("Document title", visible for Document, max 100)
  - The preview shows the LinkedIn final text and, for documents, "N pages" with thumbnails of the first 3 photos.
  - Saving an approved post that gains, changes or loses a LinkedIn version records "LinkedIn version added, waiting for approval", the Task 4 activity, or "LinkedIn version removed" (the removed target is released through `TargetCleanup::release` first).
  - EditPost gets a header action `approveLinkedIn`, "Approve LinkedIn version", visible when the post is Approved and LinkedIn is not approved. It ticks the same checklist modal as `approve`.
  - The Posts list and the Calendar title get "· LinkedIn waiting for approval" when it applies. The calendar colours stay by post state (Claude's call, recorded in the decisions file).
  - Missed list "Post now" on a LinkedIn target requires `linkedInApproved`.

- [ ] **Step 1: Write the failing tests:**
  - `composer_saves_linkedin_document_with_title`
  - `linkedin_defaults_to_document_for_carousel`
  - `linkedin_toggle_disabled_when_not_connected`
  - `approve_linkedin_action_visible_only_when_waiting`
  - `adding_linkedin_on_edit_keeps_post_approved`
  - `calendar_title_marks_linkedin_waiting`
  - `missed_post_now_refuses_unapproved_linkedin`
- [ ] **Step 2: Run** `php artisan test --filter="ComposerTest|CalendarTest|MissedPostsPageTest"`. Expected: FAIL.
- [ ] **Step 3: Implement,** following the existing Facebook and Instagram section code (lines 99–135 and 170–210 of `PostForm.php`).
- [ ] **Step 4: Run** the filter, then `php artisan test`. Expected: PASS. Then open Dev (`http://127.0.0.1:8091`), create a post with 3 photos, check the LinkedIn section and the preview, and take a screenshot for the owner.
- [ ] **Step 5: Commit** `feat(sm-013): LinkedIn version in the composer, with its own approval`.

### Task 9: Test send covers LinkedIn

**Files:**
- Create: `app/Domain/LinkedIn/LinkedInRehearsal.php`
- Modify: `app/Filament/Pages/TestSend.php` (a LinkedIn part after the Meta steps, shown only when LinkedIn is connected)
- Test: new `tests/Feature/LinkedInRehearsalTest.php`

**Interfaces:**
- Produces: `LinkedInRehearsal::run(Brand $brand, string $photoPath): list<array{step: string, ok: bool, detail: string}>`. Its steps:
  1. Key valid and its end date.
  2. Photo uploaded.
  3. Photo `AVAILABLE`.
  4. Two-page PDF made from the photo and uploaded.
  5. PDF `AVAILABLE`.
  6. The page's latest posts read back (the count).
  7. "Stopped before posting: nothing was published."
  It never calls `createPost`.

- [ ] **Step 1: Write the failing tests:** `rehearsal_runs_all_steps_without_posting` (`Http::assertNotSent` for `/rest/posts` POST), `rehearsal_reports_processing_failed`, `rehearsal_hidden_when_linkedin_not_connected`.
- [ ] **Step 2: Run** `php artisan test --filter=LinkedInRehearsalTest`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the filter, then `php artisan test`. Expected: PASS. If Dev has a LinkedIn connection, run Test send in Dev once and note the result. Otherwise note that it runs in App after the merge.
- [ ] **Step 5: Commit** `feat(sm-013): Test send checks LinkedIn uploads, publishes nothing`.

### Task 10: Records, guide and final check

**Files:**
- Create: `docs/superpowers/plans/2026-12-08-sm-013-decisions.md`
  - Every Claude's call made while building.
  - The PDF package and its licence.
  - The little-text grammar quote.
  - The calendar colour decision.
- Modify:
  - `docs/DEVELOPMENT_LOG.md`: an SM-013 entry, "Waiting for merge".
  - `docs/HOW_TO_USE.html`: a "LinkedIn posts" section covering writing, the document title, "Approve LinkedIn version", Test send, the every-2-months reconnect and that nothing appears on the websites. Update the "Updated" stamp.
- Test: the full suite.

- [ ] **Step 1: Write the docs above.**
- [ ] **Step 2: Run** `php artisan test`. Expected: every test passes (502 + the new ones); record the count.
- [ ] **Step 3: Run** `vendor/bin/pint --test`. Expected: no style errors (fix with `vendor/bin/pint` if any).
- [ ] **Step 4: Commit** `docs(sm-013): log, decisions and How to use for LinkedIn posts`.
- [ ] **Step 5:** Run the independent whole-branch review, then hand over to the owner for the pull request and merge. After the merge: update App, run Test send in App, add a "LinkedIn posts" card to the tracker's How to use panel, then make one real LinkedIn post with the owner: P03, Mon 14 Dec (spec §9).
