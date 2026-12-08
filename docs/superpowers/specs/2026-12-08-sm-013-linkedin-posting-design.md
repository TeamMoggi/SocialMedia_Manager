# SM-013 — LinkedIn posting from the app (design)

Tracker #53 (step 2 of "LinkedIn, in order"). Written 8 Dec 2026; APPROVED by the owner 8 Dec 2026 (in chat), including the calls in section 7.10.

## 1. Why

The LinkedIn company page is connected (SM-011, #19), but the app cannot post to it, so LinkedIn posts
still go through LinkedIn's own scheduler by hand. The owner wants every network posted from this one
app, with the same approval and the same safety as Facebook and Instagram. LinkedIn's Standard tier
(#41, due by 25 Nov 2027) also needs a screen recording of the app posting to LinkedIn.

## 2. Goals

- Every post can have a **LinkedIn version** next to its Facebook and Instagram versions: its own text,
  sent to the Moggies International company page (145339181) at the post's time.
- Kinds of LinkedIn post: **text only**, **one photo**, **document** (the post's photos turned into a
  swipeable PDF, owner's choice of 8 Dec 2026: this is how the carousel posts go to LinkedIn), **video**.
- The app **makes the PDF itself** from the post's photos, in their order (owner's choice of 8 Dec
  2026, option 1). The owner writes a short document title.
- Nothing goes to LinkedIn without the owner's approval, against the same five brand rules.
- **Adding or changing the LinkedIn version of an approved post does not touch its Facebook and
  Instagram versions** (no withdrawal, no Facebook copy taken back). Only the LinkedIn version waits
  for approval.
- Sent at the set time with the same retries, late handling, Missed list, Windows pop-ups and
  wake-ups as Instagram; never posted twice.
- Test send covers LinkedIn too, without publishing anything.
- Built and tested in Dev; after the merge, one real LinkedIn post with the owner at the laptop.

## 3. Non-goals

- LinkedIn posts with several separate photos (LinkedIn's photo grid): the owner chose documents for
  carousels.
- Link posts with a preview card (LinkedIn's API needs a separately uploaded thumbnail and title). A
  web address can still be typed in the text.
- LinkedIn posts on the websites. LinkedIn's terms do not allow showing posts read through this API in
  a website feed, so the "Show on website" picks stay Instagram and Facebook only.
- Statistics, comments, followers (#27, #29, #30, #34), the personal profile (#40), Standard tier (#41).
- Editing a LinkedIn post after it is published, or deleting it from the app.
- Polls, articles, events, @mentions of other pages or people.

## 4. Anti-goals (a failure even if it "works")

- A LinkedIn post goes out **without approval**, or with text or a document that differs from what
  was approved.
- **The same post appears twice** on the company page (for example after a lost connection).
- Adding a LinkedIn version **pulls back a Facebook copy** already handed to Facebook, or sends an
  approved post's Facebook or Instagram version back for approval.
- **Text cut short or changed** on LinkedIn. LinkedIn's text format treats some characters as markup.
  An unescaped "(" can make LinkedIn drop the rest of the text, and P08's text contains "(JNPT)".
- Anything public from the **Dev** copy.
- The LinkedIn key appearing on screen, in a log, an error message or chat.
- A post sent late **without asking**: late LinkedIn posts follow the same rule as Instagram.

## 5. Constraints

### The app today (main = e2a6cfa)
- A post (`posts`) has one row per network in `post_targets` (unique post + network): `type`,
  `caption`, `link`, `state`, `external_id`, `container_id`, `permalink`, `attempts`, `last_error`,
  `published_at`, `next_attempt_at`, `late_days`, `work` (JSON bookkeeping).
- `Network::LinkedInOrganization` (`linkedin_org`) exists; `PostType` has Facebook and Instagram kinds
  only, and `PostType::network()` assumes "not facebook = instagram" (must change).
- The post's photos and videos are copied into `<data>/media/posts/<post id>/`. PNG and WebP are saved
  as JPEG (SM-009).
- **Approval is per post today.** `Approval::fingerprint()` covers every target's network, type,
  caption, link and final caption, plus the media. `reopenIfChanged()` withdraws the whole post when
  the fingerprint changes. `withdraw()` releases every target, which takes back the Facebook copy.
- The publisher (`Publisher`, `TargetPlanner`, `Action`, `WakeTasks`, `TargetCleanup`) prepares
  Instagram before the time (lead minutes: light/heavy), publishes at the time, retries after 1, 4
  and 10 minutes, keeps trying every 30 minutes while the time is ahead, goes late, catches up once
  a day for up to 3 days, then the Missed list. There are Windows pop-ups on failure and one-time
  Windows wake-ups at the lead time and the post time. `PublishGuard` allows live sending only from
  the folder named `App`; Dev is a dry run.
- LinkedIn connection (SM-011): `LinkedInApi` (pinned version `202611` in `config/smm.php`, REST base
  `https://api.linkedin.com/rest`, headers `LinkedIn-Version` and `X-Restli-Protocol-Version: 2.0.0`),
  `LinkedInError` (offline, fromResponse), `LinkedInConnector`. The key is stored encrypted on the
  `linkedin_org` connected account, with scopes `rw_organization_admin`, `w_organization_social`,
  `r_organization_social`. It expires 25 Jan 2027 and the bell warns 7 days ahead.
- No ffmpeg and no Imagick on the laptop. GD and getID3 are present.
- Composer packages today: Filament 5, Laravel 13, getID3, flysystem-ftp, composer/ca-bundle.

### LinkedIn (Microsoft Learn, read 8 Dec 2026)
- **Posts:** `POST /rest/posts`. Required: `author` (`urn:li:organization:145339181`), `visibility`
  (`PUBLIC`), `distribution` (`feedDistribution: MAIN_FEED`, empty `targetEntities` and
  `thirdPartyDistributionChannels`), `lifecycleState: PUBLISHED`. Also `commentary` (the text) and
  `isReshareDisabledByAuthor: false`. Success is 201, and the post id is in the `x-restli-id` header
  (`urn:li:share:…` or `urn:li:ugcPost:…`). **There is no scheduling**: a post is public the moment it
  is created.
- **Text format ("little text"):** reserved characters must be escaped with a backslash, or text is
  lost. Hashtags have their own template, `{hashtag|\#|Tag}`. The builder must check the exact
  reserved list and hashtag template on LinkedIn's "Little Text Format" page before coding (§8).
- **Images:** `POST /rest/images?action=initializeUpload` with `{"initializeUploadRequest":{"owner":
  "urn:li:organization:145339181"}}`; PUT the file to `uploadUrl`; JPG, GIF, PNG; under 36,152,320
  pixels. Status: `WAITING_UPLOAD`, `PROCESSING`, `AVAILABLE`, `PROCESSING_FAILED`. The post uses
  `content.media.id` = image URN.
- **Documents:** `POST /rest/documents?action=initializeUpload` (same body); PUT to `uploadUrl`; PDF up
  to 100 MB and 300 pages; poll `GET /rest/documents/{urn}` until `AVAILABLE`. The post uses
  `content.media` = `{"id": <document URN>, "title": <title>}`.
- **Videos:** `POST /rest/videos?action=initializeUpload` with `owner` and `fileSizeBytes`; PUT each
  4 MB part to its own `uploadUrl` and keep each part's `ETag` in order; then
  `POST /rest/videos?action=finalizeUpload` with `video`, `uploadToken`, `uploadedPartIds`; poll until
  `AVAILABLE`. MP4, 3 seconds to 30 minutes, 75 KB to 500 MB (the page also mentions 5 GB; use the
  stricter figure). Upload addresses last about 30 days.
- **Reading back the page's posts:** `GET /rest/posts?author=<urn>&q=author&count=10&sortBy=CREATED`
  with header `X-RestLi-Method: FINDER` (needs `r_organization_social`, which the key has).
- **Version:** `202611` is current. Each monthly version is supported for at least a year.
- Development tier: 500 calls per app per day, plenty for one page.
- Privacy policy (#8): posting stores no member data. Nothing here reads comments or member names.

## 6. Approaches considered

1. **The app makes the PDF from the post's photos (chosen by the owner, 8 Dec 2026).** One small
   pure-PHP PDF package is added; the document always matches the approved slides.
2. A ready PDF added to the Library and attached to the post. Less code, but a PDF must be made by
   hand for every carousel and can drift from the slides (as when P01, P11 and P12 changed on 7 Dec).
3. (Dropped before the choice) LinkedIn's photo grid instead of a document: the owner chose documents
   for carousels, because the numbered steps must read in order.

## 7. Design

### 7.1 Kinds of LinkedIn post (`PostType`)
New cases: `linkedin_text`, `linkedin_photo`, `linkedin_document`, `linkedin_video`, labelled "Text",
"Photo", "Document (the photos as swipeable pages)", "Video". `network()` maps by prefix
(`facebook_`, `instagram_`, `linkedin_`). Rules in `MediaRules`:
- text: no media; the text is required.
- photo: exactly 1 photo, JPG or PNG, under 36,152,320 pixels.
- document: 1 to 300 photos and no videos. The PDF must come out under 100 MB. A **document title**
  is required, at most 100 characters (Claude's call: LinkedIn gives no figure; this keeps it short
  and readable).
- video: exactly 1 MP4, 3 s to 30 min, 75 KB to 500 MB.
- all kinds: the text is at most 3,000 characters after escaping (LinkedIn's limit for a post's text).
  Red when it is over, amber above 2,800.

The document title goes in a new nullable `title` column on `post_targets` (Claude's call: the
existing `link` column means a web address everywhere else).

### 7.2 Writing the post (composer)
A third section **"LinkedIn"** after Instagram, the same shape as the others: "Post on the LinkedIn
company page" toggle, "Kind of post", "LinkedIn text" (empty = the main caption), "Document title"
(document only). When the post has 2 or more photos the kind defaults to Document; 1 photo defaults to
Photo; 1 video to Video; none to Text. The toggle is off for new posts until LinkedIn is connected
(then a line says "Connect LinkedIn on the LinkedIn page first"). The preview shows the LinkedIn
version: its text as it will appear, and for a document the page count and the first pages as
thumbnails (from the post's photos; the PDF itself is made at send time, §7.4). The calendar gets a
LinkedIn colour.

### 7.3 Approval: the LinkedIn version can be approved on its own
- The post's approval keeps covering everything that exists when the post is approved, LinkedIn
  included: one approval, the same five brand rules.
- `fingerprint()` is split. The **post fingerprint** covers the media plus the Facebook and Instagram
  versions; a new **LinkedIn fingerprint** covers the LinkedIn version's kind, text, title and final
  text, plus the media. The LinkedIn fingerprint is stored on the LinkedIn target as
  `approved_fingerprint`, with `approved_at` and `approved_by` (new nullable columns on
  `post_targets`).
- On an **approved** post:
  - Adding a LinkedIn version, or changing its text, title or kind, leaves the post approved and its
    Facebook and Instagram versions untouched. Only the LinkedIn version shows "LinkedIn: waiting for
    approval". It is not sent until it is approved.
  - The **"Approve LinkedIn version"** action shows the same five brand rules to tick. Approving
    stores the LinkedIn fingerprint and syncs the wake-ups.
  - Changing the **media** still sends the whole post back for approval, as today (the media belong to
    every version).
  - Removing the LinkedIn version takes back only the LinkedIn work (§7.6) and never touches the
    others.
- A post that is not approved yet: approving it approves every version present, as today.
- The publisher sends a LinkedIn version only when `Approval::stillApproved()` holds for the post,
  **and** the LinkedIn target's stored fingerprint matches its current LinkedIn fingerprint.
- History (`Activity`) records "LinkedIn version approved", "LinkedIn version changed, waiting for
  approval" and "LinkedIn version removed".
- Problems before approval: LinkedIn not connected (block). The LinkedIn key expires before the post
  time: amber warning "LinkedIn key ends on …: reconnect before the post". It blocks at send time
  (§7.5).

### 7.4 The document (PDF)
- Made by a new `LinkedInDocument` class. It takes the post's photos (JPEG copies in
  `media/posts/<id>/`) in their order, puts **one photo per page, the page the photo's own shape**,
  with no margins, and saves it as `media/posts/<id>/linkedin-<fingerprint8>.pdf`. It is made again
  only when the media change; older PDFs of that post are deleted.
- Package: a small, pure-PHP, permissively licensed, maintained PDF writer that can place JPEG images
  (the builder picks one, `setasign/fpdf` or similar; no Imagick or ffmpeg needed). It is a
  production dependency.
- The PDF lives in the data folder, so the nightly backup carries it (about 1 to 3 MB per post).
- The document's file name shown on LinkedIn = the title, made safe for a file name, plus `.pdf`.

### 7.5 Sending (publisher)
LinkedIn works like Instagram: **prepare** before the time, **publish** at the time.
- **Prepare** (at the lead time: `light` for text and photo, `heavy` for document and video):
  1. Check that the key is valid and does not end before the post time. If it does, the target
     fails with a pop-up: "Reconnect LinkedIn".
  2. Photo: upload the image. Document: make the PDF (§7.4) and upload it. Video: initialise, upload
     the 4 MB parts, finalise. Text: nothing to upload.
  3. Poll the asset until `AVAILABLE` (every 10 s, at most 10 min for video and 3 min otherwise:
     Claude's call). `PROCESSING_FAILED` is a permanent failure with LinkedIn's reason.
  4. Store the asset URN and the upload's fingerprint in `work` (`linkedin_asset`,
     `linkedin_asset_fp`). A prepared asset is reused if the fingerprint still matches. An asset is
     never shown on the page unless a post uses it, so nothing needs deleting.
- **Publish** (at the time, as for Instagram): one `POST /rest/posts` with the escaped text and the
  asset. Before the call, save `publish_started_at` in `work`. On 201, store the URN in
  `external_id`, the permalink `https://www.linkedin.com/feed/update/<urn>/` and `published_at`.
- **Never twice:** if a publish call ends without a clear answer (timeout, lost connection, 5xx), the
  next attempt first reads back the page's 10 newest posts. If one was created after
  `publish_started_at` with the same text, the version is marked published with that URN, not sent
  again. If the read-back itself fails, the version waits (temporary failure), like Facebook's confirm
  step. This read-back costs one call per uncertain attempt.
- **Failures:** offline, 429 and 5xx are temporary, with the same retries, late and Missed handling.
  401 is permanent: "LinkedIn key not accepted: Reconnect LinkedIn", with a pop-up and the bell.
  400/422 are permanent, with LinkedIn's message in plain words. Missed list "Post now" and
  "New time" work for LinkedIn as for Instagram.
- **Wake-ups:** `WakeTasks` adds the lead time and the post time for waiting LinkedIn versions, as for
  Instagram. One wake-up serves several networks at the same time.
- **Dev (dry run):** everything up to the network calls runs (PDF made, rules checked); no LinkedIn
  call is made; the target is marked as a dry-run send, as for Facebook and Instagram today.

### 7.6 Taking back, moving, withdrawing
- Moving the time keeps the LinkedIn approval; a prepared asset stays usable.
- Withdrawing or removing the LinkedIn version before publishing clears `work`. There is nothing
  public to take back.
- After publishing, the app never deletes or edits the LinkedIn post (non-goal); the owner does that
  on LinkedIn if ever needed.

### 7.7 Text escaping
A `LittleText` helper turns the final caption into LinkedIn's text format. It escapes every reserved
character with a backslash and turns `#Word` hashtags into the hashtag template. The final caption is
the LinkedIn text, or the main caption, plus the AI line where it applies (as `CaptionBuilder` does
today). Unit tests cover P08's and P01's approved LinkedIn texts (parentheses, quotes, numbers with
full stops, hashtags, Devanagari).

### 7.8 Test send
Test send gets a LinkedIn part. It uploads a small test photo and a two-page test PDF made from it,
waits for `AVAILABLE`, and reads back the page's latest posts (proves the read-back works). It stops
before `POST /rest/posts`: **nothing is published**, and each step is reported like the Meta steps.

### 7.9 Screens and records
- Missed list, Calendar, Posts list and the post's History show LinkedIn like the other networks.
- HOW_TO_USE.html gets a "LinkedIn posts" section; the tracker's How to use panel gets a card.
- DEVELOPMENT_LOG.md gets SM-013; the decisions file lists every call made while building.

### 7.10 Details settled after the builder check (Claude's calls, 8 Dec 2026)
1. **Post state.** A post whose LinkedIn version alone waits for approval stays `Approved` (Posts list,
   Calendar). A second badge reads "LinkedIn: waiting for approval". The LinkedIn target's own
   approval is its `approved_fingerprint` and `approved_at`; there is no new post state. The gate is
   split: Facebook and Instagram need `stillApproved(post)`; LinkedIn needs that **and** a matching
   LinkedIn fingerprint. Missed-list "Post now" for LinkedIn checks both.
   - Approving a Draft or Awaiting post also stamps the LinkedIn target's fingerprint, so one
     approval covers all versions present.
   - `withdraw()` (media changed, or the owner withdraws) also clears the LinkedIn approval.
     Re-approving the post re-approves LinkedIn.
2. **Fingerprints.**
   - The post fingerprint covers the media in order, the AI-label answer and the Facebook and
     Instagram versions. It leaves out the LinkedIn target.
   - The LinkedIn fingerprint covers the media in order, the AI-label answer and the LinkedIn
     version's kind, text, title and final text, with the AI line.
   - A changed Library AI label changes both. It reopens the whole post, as a media change does today.
3. **Never twice: how the read-back matches.**
   - Compare **normalised** text: LinkedIn's little-text escapes removed, line endings and outer
     spaces trimmed. Match against the post's final text.
   - Only posts created between `publish_started_at` minus 1 minute and plus 30 minutes count. An old
     post with the same words can never match.
   - If the first read-back finds nothing after an uncertain publish, wait 60 seconds and read back
     once more before sending again. LinkedIn may take a moment to list a new post.
4. **LinkedIn-only posts are allowed.** The "Choose Facebook, Instagram or both" problem becomes
   "Choose at least one network". `TargetPlanner` gets LinkedIn branches, which mirror Instagram's.
5. **Dev and Test send.** Dev's *publisher* makes no LinkedIn call (dry run, `PublishGuard`, as
   today). Dev's *Test send* makes the same calls as App's: uploads and read-back, never
   `POST /rest/posts`. This matches the Meta Test send, which also runs from Dev with Dev's own key.
   Uploaded assets that no post uses are never visible.
6. **PublishGuard:** prepare-step uploads count as live sending. They are blocked outside `App`, as
   for Instagram's relay uploads.
7. **Old prepared assets.** Right before publishing, the app GETs the stored asset. If it is no longer
   `AVAILABLE` (or LinkedIn does not know it), the asset is prepared again within the same run when
   time allows. Otherwise it is a temporary failure with the normal retries.
8. **Code placement.** Upload, poll, post and read-back methods are added to `LinkedInApi`, with the
   same pinned version and Restli headers. `LinkedInError` gains a "temporary" flag: offline, 429 and
   5xx are temporary; 401 needs a reconnect; other 4xx are permanent. A small `LinkedInSender` (like
   `InstagramSender`) holds the prepare and publish steps.
9. **Which page.** The author URN comes from the brand's connected `linkedin_org` account
   (`external_id`), not from config. There is one LinkedIn page per brand.
10. **3,000 characters** are counted on the escaped text, which is the stricter count.

## 8. Left to the builder
- The exact little-text reserved characters and the hashtag template, from LinkedIn's "Little Text
  Format" page (read it, quote it in the decisions file).
- Which PDF package (§7.4), with its licence noted in the decisions file.
- How the composer shows the document's first pages (thumbnails of the first 3 photos is enough).
- Error message wording, in the app's plain style.
- Test layout: a stand-in LinkedIn (`Http::fake`) answering like the documented endpoints, including a
  publish that times out after LinkedIn created the post (read-back test), `PROCESSING_FAILED`, 401,
  and a 429 followed by success.

## 9. Rollout
1. Build and test in Dev on `feat/sm-013-linkedin-posting`; independent final review; the owner merges.
2. Claude updates App (pull, composer install, migrate, smm:doctor). Test send in App with the
   LinkedIn part: nothing published.
3. **One real LinkedIn post with the owner at the laptop.** It is the LinkedIn version of the next
   plan post that has none yet (P03, Mon 14 Dec, if the merge is ready by then). The owner approves
   its LinkedIn text first (Instagram tracker C8).
4. Then the remaining plan posts get their LinkedIn versions in the app. P08 and P01 already went
   through LinkedIn's own scheduler and are not added again. LinkedIn joins the pilot (#26); #13 can
   close.
