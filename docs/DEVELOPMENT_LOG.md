# SocialMedia Manager — development log

Newest entry first. Ids SM-001, SM-002, ... Each entry says what changed, why, how it was checked, the commits, and where it stands: **Dev** (Claude's working copy) and **App** (the owner's running copy). Tracker: https://claude.ai/artifact/Vq8Q6jpWRxQ645PNxv7PDp

---

## Fix — three more tests that depended on today's date (18 Dec 2026)

**Why:** two tests in `PublishingReviewFixesTest` started failing once their post time, 14 Dec 2026, had passed: taking a Facebook copy back reads the real clock on purpose (a post that may already be out is not taken back). A run with the clock moved forward found one more that would fail after 28 Jan 2027: `ApprovalTest::test_key_ending_before_post_time_warns` (approval refuses a past time).

**What changed:** each of the three tests now sets the clock to the time it simulates, as in the 7 Dec fix. No app code changed.

**Checks:** full suite 596 of 596 pass today. With the clock moved to 20 Jan 2027 and to 15 Mar 2027 (a temporary switch in the test setup, not committed) nothing else fails, so no other test runs out before mid-March 2027. The other fixed dates in the tests are either times passed in explicitly or LinkedIn key end dates checked against those times.

**Where:** branch `fix/sm-015-live-and-date-tests` in Dev. **Waiting for merge.** After the merge: `git pull` in App; nothing else (tests only, plus this log and the guide).

---

## SM-015 — "Posted" in the Posts list's State filter (18 Dec 2026)

**Why:** you asked for a **Posted** choice in the State filter (18 Dec 2026). Published posts were listed as *Approved*, mixed with the posts still to go out, and showed a red check only because their time had passed.

**What changed**
- The State filter has a fourth choice, **Posted**: approved posts published on every network they have. It is worked out from each network's sending state; nothing new is stored.
- **Approved** in the filter now means approved and still to go out on at least one network, so Approved and Posted never list the same post. A post sent on one network but not (yet) on another stays under Approved.
- The **State** column shows **Posted** (blue) for those posts, and their **Red checks** show 0.

**Checks:** 3 new tests in `ComposerTest` (each filter choice lists the right posts; the Posted label and 0 red checks; the Posted rule with a missed network, a draft and a post without networks), written first and seen failing; `ComposerTest` 19 of 19 pass; code style clean. Full suite 594 of 596: the 2 failures (`PublishingReviewFixesTest`, fixed date 14 Dec 2026 now in the past) fail the same way on main without this change, to be fixed separately.

**Where:** merged 18 Dec 2026 (pull request #16, main `db0d298`) and **live in App** the same day: App pulled, caches cleared, `smm:doctor` OK. Checked in App: **Posted** lists the 7 posts already out (P09, its LinkedIn version, P08, P01, P03, R1, P11), and the Posts page shows the Posted choice and badges. Tracker #55 done.

---

## SM-014 — "How to use" and "Development log" in the side menu (8 Dec 2026)

**Why:** you asked where to find the guide and this log in the app (8 Dec 2026). They were only files in the docs folder.

**What changed**
- Two new items at the bottom of the side menu: **How to use** opens this app's guide (`docs/HOW_TO_USE.html`, with its logo) and **Development log** opens this log as a readable page. Both open in a new browser tab and are read from the running copy's own docs folder, so App always shows App's version.
- Only this computer can open them, like the rest of the app; the guide's pictures are served only from `docs/assets`.

**Checks:** 6 new tests (menu links in a new tab, guide, its picture, nothing outside `docs/assets`, the log page, other computers refused); full suite 593 of 593 pass; code style clean. In Dev the two pages, the logo and the menu links were opened on a running copy.

**Where:** merged 8 Dec 2026 (pull request #15, main `36dd7d5`) and **live in App** the same day: App pulled, caches cleared, both pages open in the running App. Tracker #54 done.

---

## SM-013 — LinkedIn posting from the app (8 Dec 2026)

**Tracker:** #53 (LinkedIn posting from the app), step 2 of the "LinkedIn, in order" card. Design: `docs/superpowers/specs/2026-12-08-sm-013-linkedin-posting-design.md` (approved by you on 8 Dec 2026). Plan: `docs/superpowers/plans/2026-12-08-sm-013-linkedin-posting.md` (built Native). Decisions: `docs/superpowers/plans/2026-12-08-sm-013-decisions.md`.

**What changed**
- **Writing:** a **LinkedIn** section on each post, after Instagram: *Post on the LinkedIn company page*, the kind (Text, Photo, Document, Video), its own text (empty = the main caption) with a counter of the characters as LinkedIn counts them, and a **Document title** for documents. The kind is suggested from the files: 2 or more photos give Document, 1 photo gives Photo, 1 video gives Video, otherwise Text. The switch is off and greyed out until LinkedIn is connected.
- **Document (your choice A and option 1):** the app makes a PDF from the post's photos itself, one photo per page, each page the photo's own shape, kept next to the post's copies and made again only when the photos change. LinkedIn shows it as swipeable pages.
- **Own approval:** approving a post approves its LinkedIn version too. A LinkedIn version added or changed after that waits for **Approve LinkedIn version** (same brand rules), and the post itself, its Facebook copy and its Instagram version stay approved and keep going. The Posts list, the Calendar title and the preview say "LinkedIn waiting for approval" while it waits. A LinkedIn key that ends before the post time shows a warning at approval.
- **Sending:** LinkedIn cannot schedule, so the app does it like Instagram: the photo, PDF or video is uploaded 15 minutes ahead (30 for a document or video), and the post is created at its time. The text is sent in LinkedIn's "little text" form, so brackets such as "(JNPT)" and hashtags arrive as written. **Never twice:** before creating the post the app notes the moment; if the answer is lost, it reads the page's newest posts twice, 60 seconds apart, and keeps a post with the same text from that moment rather than send again. Retries after 1, 4 and 10 minutes, three catch-up days, the Missed list and pop-ups work as for Instagram. A refused key stops with "press Reconnect LinkedIn". **Post now** on a LinkedIn line of the Missed list needs the LinkedIn version approved.
- **Test send:** a new **Run LinkedIn test send** button (shown when LinkedIn is connected) checks the key, uploads one photo and a 2-page PDF made from it, waits until LinkedIn has processed both, reads back the page's newest posts, and stops before posting.
- **Dev copy:** the publisher in Dev never calls LinkedIn (dry run), and creating a post is blocked outside the App folder.
- New package: `setasign/fpdf` 1.9.0 (MIT) for the PDF.

**Checks:** 85 new tests across 10 tasks and the review fixes; full suite 587 of 587 pass; code style clean on the changed files. **Independent review of the whole branch** (a fresh reviewer, 8 Dec): no critical issues; 3 important ones fixed, each with a test that failed first: a LinkedIn key that has ended now stops the post with a "Reconnect LinkedIn" pop-up and a Missed entry (before, the version waited silently); Hindi hashtags such as #निर्यात are kept whole; a version changed during its upload is uploaded again instead of the old file being used. 8 minor points are left for later (decisions file). In Dev (on DevData, sample post 3 with 3 photos): the LinkedIn section, the character counter, the document title, and the preview card ("3 pages", first 3 photos) show as designed; Dev has no LinkedIn connection, so its check rightly says "connect LinkedIn". The real LinkedIn Test send runs in App after the merge.

**Where:** merged 8 Dec 2026 (pull request #13, main `d182e44`) and **live in App** the same day: App updated (FPDF installed, LinkedIn columns added), `smm:doctor` OK, LinkedIn Test send passed all 7 steps (nothing published). Next: the first real LinkedIn post from the app (P09 frozen packs), then P03 on Mon 14 Dec.

---

## Fix — six tests that depended on today's date (7 Dec 2026)

**What changed:** tests only, no app code. Six tests used fixed dates of 3 to 6 December 2026. Once those dates had passed they failed, because the app rightly refuses times in the past and Facebook's checks use the real clock. Each test now sets the clock to the moment it is pretending it is:
- Calendar ×3 and Composer: the clock is set to 1 Dec 2026, so 4 to 6 Dec is still in the future.
- Publisher (a changed post's Facebook copy is withdrawn) and the Facebook lost-connection test: the clock is set to each run's time. `FacebookSender` keeps using the real clock on purpose: it is the safety check that never deletes a public post, and it is how a lost post is recognised on the retry.

**Checks:** full suite 502 of 502 pass (the earlier 6 failures are gone). **Where:** branch `fix/date-bound-tests`. App is not affected (tests only).

---

## SM-012 — Website posts (6 Dec 2026)

**Tracker:** #47 to #51 (pick Instagram and Facebook posts for moggiesinternational.com and moggies.in, send them, take them off, keep them right). Website side: Website Tracker WEB-144 (receiver, site plugin 1.66.0) and moggies.in MI-055 (receiver, site plugin 0.20.0), both live. Design: `docs/superpowers/specs/2026-12-06-sm-012-website-posts-design.md`. Plan: `docs/superpowers/plans/2026-12-06-sm-012-website-posts.md`, approved by you on 6 Dec 2026 (built Native). Decisions: `docs/superpowers/plans/2026-12-06-sm-012-decisions.md`.

**What changed**
- **Websites page** (left menu): each site's name, short name, address and key (stored encrypted, never shown again), with **Test**. Real addresses must be https; plain http is allowed only for the local copies `moggies.local` and `moggies.inadmin`. The two Moggies sites are added by the database update.
- **Website posts page** (left menu): every live Instagram and Facebook post of the brand (read from Meta), one tick column per site, the state per site ("On .com ✓ · moggies.in waiting"), filters, **Website details** (website caption, picture description, AI tick), **Refresh from Meta** and **Send now**. A Facebook copy of an Instagram post is shown once, as the Instagram post. A note appears when a site has more than 30 ticks (the site keeps the newest 30).
- **Posts:** a **Show on website** section when writing a post and a **Show on website** button on a saved post. The post goes to the sites once it is live. These fields are not in the approval fingerprint.
- **Sending** (`smm:websites:send`): signed requests (HMAC-SHA256, 5-minute window) to each site's `/moggies/v1/social-posts`. The picture is cut to a 600-pixel square WebP under 400 KB. The caption has hashtags removed and is at most 600 characters.
  - While a site holds fewer than 3 app posts it is in **switch-over**: every wanted picture is prepared first and all are sent in one pass, so the home page changes once.
  - Failures retry after 1, 5 and 15 minutes, then in the daily run. A refused key waits until the key is saved again. One bell message per failure.
  - Unticked posts are taken off (DELETE, with a POST fallback for hosts that block DELETE). A post deleted on Instagram or Facebook is taken off by itself.
  - In a copy outside the App folder nothing goes to a real site (the publish guard), only to the local copies.
- **Runs:** 09:00 daily run reads posts from Meta, then sends and compares with what each site holds; while the app is open, a send runs within a minute when there is work.
- **Import of today's hand-made lists** (`smm:websites:import-picks docs/website-picks-2026-11-22.json`): 6 posts, 3 on .com and 4 on moggies.in (the Doha Reel on both). These are the lists as merged today, after the posts you took off after 22 Nov. The Doha Reel gets the .com caption on both sites (one website caption per post); moggies.in's card wording for it changes at the switch unless you edit it in Website details before Send.
- **smm:doctor** prints one line per site: "key saved" or "no key yet".

**Checks**
- 94 new tests across 11 tasks and the review fixes; full suite 501: 495 pass. 6 failures existed before this work and depend on today's date (Calendar ×3, Composer, Publisher, PublishingReviewFixes Facebook lost connection); they are left for a separate fix. 1 pop-up timing test failed once under load and passes on its own.
- **Independent review of the whole branch** (a fresh reviewer, 7 Dec): 1 critical and 4 important issues, plus one minor one treated as important. 5 are fixed, each with a test that failed first:
  - the app now reads the sites' list of posts in the form the receivers send it (the Test button and the daily compare would have stopped once a site held a post);
  - caption and picture description limits are counted in bytes, as the receivers count them (emoji, ₹ and Hindi would have been refused);
  - a post on both networks waits for its Instagram version, even when Facebook publishes first;
  - a post Meta does not return keeps the open app busy for at most an hour, then the daily run tries again;
  - an empty read from Meta no longer marks every post gone.
  - The rest are left for later (see the decisions file).
- **Dev, 7 Dec 2026, on DevData:** migrate and seed added both sites; Refresh from Meta read 47 Instagram and 4 Facebook posts; the import matched all 6 entries (7 picks) and a second run changed nothing; Send with no keys sent nothing ("2 site(s) without a key"); smm:doctor shows "no key yet" for both.
- Not yet: the send to the local `moggies.local` (needs Local started by you); `moggies.inadmin` is skipped because its local copy is on another branch without MI-055.

**Where:** merged as pull request #10 (main 00b6ffe), after main's Facebook 28-day fix was merged into the branch (docs-only conflicts, both log entries kept). **App: live since 7 Dec 2026.** Claude stopped the app, copied the database to `Backups\database-before-sm012-2026-12-07.sqlite`, then ran the update (pull, packages, the website tables, caches); smm:doctor all OK with "no key yet" for both sites. You saved both keys and pressed Test; Claude ran Refresh from Meta (47 Instagram, 5 Facebook), the import (6 matched) and Send: 7 sent, 0 failed. Checked on live the same day: the .com shows 3 posts and moggies.in 4, the same posts in the same order as the hand-made lists, pictures are the app's WebP files, the cached home pages show them too, and the daily compare found nothing to change. The Doha Reel now has the .com caption on moggies.in as well. Not done: the run against the local site copies (Windows Smart App Control blocks Local's PHP). Records: SocialMedia Manager tracker #47 to #51 done with a How-to card; Website Tracker #124 and #126 and Moggies.in Tracker #56 done; Change Record CR-014 and CR-015; website logs WEB-144 and MI-055 on docs branches.

---

## Fix to SM-010 — Facebook takes scheduled posts at most about 30 days ahead (7 Dec 2026)

**What was found:** in App, the Facebook copies of the posts for Mon 4 Jan and Wed 6 Jan 2027 (12:30 India time) stopped as "failed" with Meta's answer "(#100) The specified scheduled publish time is invalid." The app hands a Facebook post over as soon as it is at most `facebook_max_days` ahead, and that was 75 (from Meta's page, read 26 Nov). The daily run of 5 Dec tried them 30 days 3 hours ahead and Meta refused; the post for 1 Jan, handed over on 4 Dec 28 days 1 hour ahead, was accepted. A refusal counts as permanent, so the app never tried them again. Instagram was not affected (it is sent at the time).

**What changed**
- `config/smm.php`: `facebook_max_days` 75 → **28**, which stays inside what Facebook accepted. A post further ahead waits; the daily run hands it over once it is 28 days ahead or closer. The same value decides whether a changed time is passed to Facebook (`TargetCleanup`).
- The comment in `FacebookSender` and the How-to-use guide's timing line say the same.

**Checks**
- `TargetPlannerTest`: the 75-day test now checks 28 days, and a new test replays the real case (refused on 5 Dec 04:17 UTC for 4 Jan 07:00 UTC: now waits; handed over from 7 Dec 07:00 UTC). Both failed before the change.
- Full suite: 403 of 409 pass. The other 6 (CalendarTest ×3, ComposerTest ×1, PublisherTest ×1, PublishingReviewFixesTest ×1) fail the same way on `main` without this change: their fixed dates are now in the past ("Pick a time in the future"). They are left for a separate fix.

**After the merge:** update App (pull, `php artisan optimize:clear`). Then the two failed Facebook copies need one click each: **Missed posts → New time**, keeping the same time (Mon 4 Jan 12:30 and Wed 6 Jan 12:30). That keeps the approval, sets the Facebook copy back to waiting, and the daily run hands it over once it is 28 days ahead (4 Jan from 8 Dec, 6 Jan from 10 Dec). Facebook deletes the unused temporary photos of the refused tries by itself.

**Where:** branch `fix/facebook-schedule-window` (separate worktree `Dev-FbFix`, because Dev holds SM-012). App: not yet.

---

## SM-011 — Connect the LinkedIn company page (26 Nov 2026)

**Tracker:** #19 (connect the LinkedIn company page), after #10 (LinkedIn approved app 265142813 for the Community Management API, Development tier, on 25 Nov 2026). Design: `docs/superpowers/specs/2026-11-26-sm-011-linkedin-connect-design.md`. Plan: `docs/superpowers/plans/2026-11-26-sm-011-linkedin-connect.md`, both approved by you on 26 Nov 2026 (built Native). Built on its own branch from main, so the publisher work (SM-010) is untouched.

**What changed**
- **LinkedIn page** (left menu, after Meta): Client ID and Client Secret (**Save app details**), the connected page with its key's end date, **Connect LinkedIn** / **Reconnect LinkedIn** and **Check the key now**.
- **Sign-in:** Connect moves the browser to `http://localhost:{port}` (8090 App, 8091 Dev; both addresses saved in LinkedIn's portal on 26 Nov), opens LinkedIn, and LinkedIn sends you back to `/linkedin/callback`. You end on the LinkedIn page at the usual `127.0.0.1` address with the result.
  - A sign-in link works once, for 10 minutes. Cancel, a wrong account or a missing permission saves nothing, and a working connection stays as it was.
  - The app connects only if the signed-in LinkedIn account is an **Administrator** of the brand's page (Moggies International = 145339181).
- **Permissions asked:** `rw_organization_admin` (find and manage the page), `w_organization_social` (post as the page, next step), `r_organization_social` (read the page's posts back). No personal-profile permissions; comment permissions come with the comments inbox (#34).
- **Key:** LinkedIn's keys last 60 days and our tier gets no renewal keys. The key is stored encrypted on the LinkedIn connected account with its end date; the usual warning comes 7 days before, then **Reconnect LinkedIn**.
- **Daily check** (`smm:check-accounts`, 09:00): asks LinkedIn which pages the key administers. A refused key or a page no longer administered marks the account "Problem" with one bell message; no internet, LinkedIn's own trouble or its daily limit changes nothing.
- **API version** `LinkedIn-Version: 202611` (newest on 26 Nov 2026; LinkedIn supports each version at least a year). Development tier allows 500 calls a day; connecting and the daily check use a few.
- Only the page id, name, role and permissions are stored, no member data (LinkedIn's data rules).

**Checks**
- 54 new tests (client, credentials, connector, sign-in round trip, page, daily check, server-log redaction); full suite 306/306.
- **Independent review of the whole branch** (a fresh reviewer, 26 Nov): no critical issues, 2 important ones, plus one minor one treated as important. All 3 are fixed, each with a test that failed first:
  - the daily check now marks "Problem" only when LinkedIn refuses the key (401) or the page access (403); anything else is "could not check now";
  - **Check the key now** records its result like the daily check;
  - the sign-in code is hidden in `logs/server.log`.
  - 6 small points are left for later (see the decisions file).
- **Real sign-in, 26 Nov 2026, 11:55 India time**, in a separate test copy (`Dev-LinkedIn`, data `DevLinkedInData`, port 8091). You signed in as Moggies In and pressed Allow.
  - Connected: Moggies International (145339181), role ADMINISTRATOR, key valid until 25 Jan 2027.
  - LinkedIn granted exactly `r_organization_social`, `rw_organization_admin`, `w_organization_social`.
  - `smm:check-accounts` printed "LinkedIn key: works." (version 202611 and LinkedIn's real `organizationAcls` reply work).
  - The server log shows `/linkedin/callback` with no code. Nothing was posted (dry run).
- Setting up a fresh copy: if packages are installed before `.data-dir` exists, run `php artisan filament:upgrade` afterwards, or the screens load without their styles.

**Where:** branch `feat/sm-011-linkedin-connect`. Dev: built, reviewed, real sign-in done. App: not yet (after the merge you connect once more in App on 8090; each copy keeps its own key).

---

## SM-010 — Automatic posting (26 Nov 2026)

**Tracker:** #24 (publisher), and the start of #26 (pilot). Part 3 of the build. Design: `docs/superpowers/specs/2026-11-18-phase1-posting-design.md` §7. Plan: `docs/superpowers/plans/2026-11-26-sm-010-publisher.md` (approved by you on 26 Nov 2026; built Native). Decisions and deferred items: `docs/superpowers/plans/2026-11-26-sm-010-decisions.md`.

**What changed**
- **One command, `smm:publish-due`**, walks every network version of every approved post and asks a pure planner what to do now. It runs from wake-up tasks, every minute while the app is open, and in `smm:daily`. A lock lets only one run work.
- **Facebook:** handed over with a scheduled time when it is 10 minutes to 75 days ahead; published by the app at its time when closer; confirmed afterwards (not public an hour late = a notice). Changing, withdrawing or deleting the post updates or deletes Facebook's copy.
- **Instagram:** files go to the Hostinger folder and containers are made 15 minutes (30 for video and carousels) before; publish at the time; link saved; folder cleared. A guard saved before the publish call stops a second post after a crash.
- **Retries and the next-day rule (your change of 26 Nov):** temporary errors are tried again after 1, 4 and 10 minutes; permanent ones stop at once. A post not sent within 15 minutes is **Late** and is tried once on each of the next three days; after that it is **Missed** and waits for you.
- **Missed posts** page (Post now, New time), sending state in the post list, a Sending block on each post, calendar colours.
- **Wake-ups and pop-ups:** one-time Windows tasks per moment (`wake-at.ps1`, Interactive and wake-to-run, no administrator prompt), `notify.ps1` for the pop-up; `smm:doctor` warns when wake timers are off while a post is waiting.
- **Safety:** nothing is sent unless `Approval::stillApproved()` is true; Dev never calls Meta to publish or upload (the senders refuse unless the graph is live).
- **For Claude:** see "For Claude: publishing commands" in the how-to guide.

**How it was checked:** an independent final review (opus) found 3 critical and 9 important problems (double posts after a lost connection, deleting an already-public Facebook post, stale copies); all fixed test-first. 354 tests green (planner, both senders, the publisher incl. the retry, late, missed and crash cases, approval hooks, wake times, pages, an end-to-end pass); `wake-at.ps1` made and removed a real task in Dev without a prompt; `smm:publish-due` ran in Dev against DevData (dry run). Not checked yet: a real post (needs the merge, the App update and you at the laptop), the Windows pop-up on screen, wake from sleep for a real post.

**Where it stands:** Dev: built on `feat/sm-010-publisher`. App: not yet.

---

## SM-009 — Library, writing posts, approval, calendar (22 Nov 2026)

**Tracker:** #20 (media library), #21 (composer), #22 (approval), #23 (calendar). Part 2 of the build. Design: `docs/superpowers/specs/2026-11-18-phase1-posting-design.md`. Plan: `docs/superpowers/plans/2026-11-22-sm-009-library-composer.md`, approved by you on 22 Nov 2026 together with its four choices (built Native).

**What changed**
- **Library** (left menu): every photo, video, voice-over, music file and script in Markting Social Media.
  - **The folder is only read**: the app never changes, moves, renames or deletes anything there.
  - New files are found when the app opens (in the background), every morning, and with **Look for new files**.
  - A file that has gone is marked Missing, not deleted. If the same file turns up under another name, it keeps its labels.
  - Labels: kind, product range, AI-made, shows people, description. The first guess comes from folder and file names.
  - Each file shows which networks it **fits** (Instagram photo, Story, Reel, Facebook photo or video), with a thumbnail and a preview.
  - **Folders** can be given proper names.
- **Write a post** (Posts): one main caption, a time in India time, and the photos and videos in order, picked from the Library and **copied into the post**. PNG and WebP are saved as JPEG.
  - A Facebook version (text, link, photo(s), video) and an Instagram version (photo, carousel of 2 to 20, Reel, Story), each with its own text if wanted.
  - **Preview and checks** under the form: red *Must fix* and amber *Note*.
- **Approve**: tick the five brand rules (editable in Brand settings), then Approve. Approve is greyed out while anything must be fixed.
  - Changing the text, a version, or the photos and videos (even their order) of an approved post sends it back for approval. Changing only the time does not.
  - Every step is in the post's History.
- **AI label**: when an attached file is AI-made and shows people, the Facebook caption ends with "Visuals made with AI" and Instagram's own AI label is set for sending.
  - A post can't be approved while an AI-made file's "shows people" is not answered.
- **Calendar**: week and month views coloured by state; drag a post to another time. Posts in the past can't be moved.
- **Test send** now picks its photo and video from the Library.
- **For Claude:**
  - `smm:media:find` searches the Library and prints full paths and facts.
  - `smm:media:label` applies a labels file: labels and folder names only, logged as "by Claude", all or nothing.
  - `smm:doctor` reports whether the Library folder is found.
- **New add-ons:**
  - **james-heinrich/getid3** reads video facts in pure PHP (there is no ffmpeg on the laptop); added with your OK.
  - **FullCalendar 6.1.15** (MIT) is kept as one file in `public/vendor`, so the calendar works offline and no plugin can break it.
- **Meta's limits** were taken from Meta's v27.0 documentation on 22 Nov 2026: Instagram photos are JPEG only, up to 8 MB, shaped 4:5 to 1.91:1; Reels run 3 s to 15 min, up to 300 MB; Story videos up to 60 s; carousels hold 2 to 20 items; captions take up to 2,200 characters and 30 hashtags; Facebook photos up to 10 MB.
- **No posting yet:** approved posts are not sent until SM-010.

**Checks**
- **Independent review of the whole branch** (a fresh reviewer, 22 Nov): it found 1 critical issue (two ways an approved post's content could change while it stayed approved) and 5 important ones. All are fixed, plus 2 small ones that mattered in practice. Each fix has a test that failed first.
  - Approval now covers what each network will actually send, including the AI line. A label change in the Library sends approved posts that use the file back for approval. Part 3 gets a single "still approved" check to run before sending.
  - Saving a post is all or nothing: a photo that can't be copied shows a plain message and changes nothing.
  - A post whose original file was deleted can still be saved.
  - Very large PNG or WebP pictures (over 40 megapixels) are refused before they could run the laptop out of memory.
  - The preview shows the post's own copy, not the Library's current file.
  - A time changed in the form follows the calendar's rules (future only, logged).
  - The week view shows the whole day, opening at 07:00.
  - `smm:media:find` finds names with "_".
  - A folder that holds the app's own data or code can't be added as a Library folder.
  - 13 smaller points are noted for later; none affects posting.
- 252 tests pass. They include:
  - Scanning never changes the source folder; a renamed file keeps its labels; an unreachable drive marks nothing missing; a locked file is skipped and found next time; a second scan at the same time is skipped.
  - Every rule is tested at its exact edges.
  - Copies survive a renamed original; PNG becomes JPEG on white.
  - Approval refuses blocking problems, unticked rules, unanswered AI files, accounts that are not connected, and past times.
  - A content change reopens approval and a time change does not.
  - Calendar times stay in India time around midnight.
  - Another brand's posts can't be listed, opened or moved (checked with real requests).
- **Your real folder, read-only proof (Dev, 22 Nov):** all 238 files were listed with size and date before and after a full scan, and the lists were identical. The first scan indexed 237 files in 7 s and the next took 1 s. 156 files can go in posts; every file's facts were read; 27 are marked AI-made.
- **Finding:** 53 of your videos (Filmora exports among them) have their index at the end of the file. Meta's rules ask for it at the front, but a Test send on 22 Nov showed Instagram accepting such a video ("Custromer out side Final.mp4"). So it is an amber note, not a block.
- **Same Test send:** the Facebook **video** upload was refused because the system user no longer has full control of the Page; Meta now lists no Page access for it. Facebook photos and Instagram still worked. This is on the tracker (#52) for you to fix in Business settings before the first Facebook video post.
- **Screens in Dev (headless Edge, 1366 and 390 px):** Library, Folders, Posts, a post's page, New post, Calendar and Test send all open with no script errors and no sideways scrolling.
  - The Approve dialog lists the brand rules.
  - A post dragged on the calendar moved from Tue 24 to Wed 25 Nov 11:00 and kept its time of day.
  - The test post was then deleted.

**Commits:** branch `feat/sm-009-library-composer` (from main `0f3808a`), one commit per task, merged as pull request #6 (main `2b91dd4`).

**Where:** Dev — built and checked, 22 Nov 2026. App — **live 23 Nov 2026**:
- App updated after the merge: pull, the new package (getID3), four database updates, caches cleared; self-check all OK.
- First real Library scan in App: 237 files new, none changed, moved or missing. The library folder was compared before and after (241 files, 914 MB) and is unchanged.
- The Library, Folders, Posts, create-post, Calendar and Meta pages all open in App. No post has been created or approved in App yet.
- Still to do: part 3 (SM-010, automatic posting, must call `Approval::stillApproved()` before sending).

---

## SM-008 — Connect Facebook and Instagram, Hostinger folder, Test send (19 Nov 2026)

**Tracker:** #18 (connect Facebook and Instagram), #11 (Hostinger folder). Part 1 of the next build (design `docs/superpowers/specs/2026-11-18-phase1-posting-design.md`, approved 19 Nov 2026; plan `docs/superpowers/plans/2026-11-19-sm-008-meta-connect.md`; build notes `…-sm-008-decisions.md`).

**What changed**
- **Meta (Facebook & Instagram)** page: you type the App Secret and the **permanent Meta key** (system user "Moggies SMM App", never expires). The app checks the key with Meta (right app, valid, permissions) and connects the Page **Moggies International** and **@moggies_international** by itself. Secrets are stored locked and shown only as "Saved on <date>".
- **Daily key check** at 09:00: if the key stops working, Facebook and Instagram show "Problem: reconnect" with one message under the bell; no internet means no change.
- **Hostinger folder** page: the FTP details of the hidden folder Instagram downloads from (password locked, never shown) and **Test the folder** (lock file, upload, download, can't be listed, delete, gone).
- **Test send** page (and `smm:meta:rehearse`): one photo and one video from Markting Social Media go through every step to Instagram (up to a prepared post) and Facebook (unpublished upload, read back, deleted). **Nothing is published**; every uploaded file is removed.
- **Safety:** every Meta call that would publish is refused before it is sent unless the copy is App in live mode, so Dev can never post. `smm:meta:test-post` (App only) makes the one agreed visible Facebook test post and deletes it.
- **Wake-up trial** (`scripts/windows/wake-trial.ps1`): without an admin prompt the app may create a one-time wake task (yes) but not change the Daily task (no); the task ran on time. Wake timers are "important only" plugged in and off on battery, so the sleep test runs with you.
- Project plan amended to v1.1 (6 Dec target, photos and videos through the relay, library reads Markting Social Media in place, permanent key).
- **Secure connections on Windows** (found while saving the first key, 19 Nov): PHP on the laptop had no list of trusted certificate authorities, so every call to Meta and the website failed (curl error 60) and the app wrongly said "no internet". Every web request now checks certificates against php.ini's or the system's list where one exists, otherwise Mozilla's list from the package **composer/ca-bundle** (added with your OK). Certificate checking stays fully on.
- **Facebook videos need full control of the Page** (found in the first Test send, 19 Nov): with partial access Meta refused the video upload (error 200, "sufficient administrative permission") while photos worked. You gave Moggies SMM App full control of the Page. The Meta page now says exactly that instead of "the key is missing a permission"; How to use and the design list the access levels.

**Checks**
- An independent review of the whole branch found no critical issue and 5 that needed fixing; all are fixed, each with a test that failed first: Meta's temporary trouble no longer marks the key as broken, and accounts recover by themselves when the key works again; clearer messages for a wrong App Secret or a garbled key; a new key is saved only once Meta accepts it; the test post is remembered as soon as Facebook accepts it; Dev now allows only writes known to be safe (a scheduled upload is refused too); a failed upload is deleted at once and leftovers older than 2 hours are swept daily; each daily job runs on its own, so a problem never stops the backup; secrets are kept out of error traces.
- After the certificate fix, a real call from Dev (no key sent) reached Meta, the website folder and LinkedIn; before it, the same call failed with curl error 60.
- **Setup with you in Dev, 19 Nov:** key #1 valid, never expires, all permissions (one extra, instagram_manage_messages, to leave out of App's key); Page and Instagram connected; Hostinger folder test passed all 6 steps; **Test send against the real accounts passed all 12 steps** (photo and 5-second video to Instagram up to a prepared post, both to Facebook unpublished, all removed; nothing published).
- 131 tests pass, including: every web request names a certificate list; too little Page access is named as such, not as a key permission; Dev refuses every publishing call before any request; secrets never appear on screen or in the database unencrypted; pasted keys with spaces or line breaks are cleaned; a key for another app, an invalid key, missing permissions, no Page, a Page without Instagram are each explained; a new key updates the accounts in place; the folder test leaves only the lock file, fails without the "noindex" header or when the folder can be listed, and treats a cached copy as a note; Test send never calls publish (also in live mode) and cleans up after an Instagram error or a failed Facebook read; file names with spaces, "!", "&" and Hindi letters work; no test can reach Meta or the website for real.

**Commits:** branch `feat/sm-008-meta-connect`, merged as pull request #3 (main `b892c9c`, 19 Nov).

**Where:** Dev — built and set up with you (Meta key #1, Hostinger folder, Test send passed 19 Nov). App — **live 20 Nov 2026**:
- App updated after the merge (packages including the certificate list; self-check all OK; a real call from App reaches Meta).
- You made the Meta app Live (privacy policy and category; Meta asked for no app review) and saved the App Secret, key #2 and the Hostinger folder in App. Key #2 is valid, never expires and differs from Dev's key; it also carries `instagram_manage_messages`, harmless while Instagram's Messages access is off (optional: make it again without).
- Test the folder passed 6 of 6 and the Test send 12 of 12 in App with the Meta app Live; Meta showed nothing new on the Page or Instagram afterwards.
- The one agreed Facebook test post (ref ff5be4) was seen by a signed-out browser and deleted 45 seconds later; Facebook now shows it as unavailable.
- **Wake-up test with the laptop asleep, 21 Nov 2026 (with you, plugged in):** with "Allow wake timers" on "important only", the laptop slept straight through the app's wake time. With your OK it was set to **Enable when plugged in** (battery stays off; no administrator prompt needed). On the next run the laptop **woke by itself on time** (slept 19:39:58, woke 19:42:18, the task ran 19:42:48 against 19:42:46 planned), and Windows names the app's task as the wake source. Part 3 will give each queued post its own wake-up. Details are in `…-sm-008-decisions.md`.

---

## SM-007 — Runs only when needed (14 Nov 2026)

**Tracker:** #16 (changed at the owner's request: "keeping the app running every time will hamper my system").

**Measured before the change (App, 14 Nov):** the always-running server used about 47 MB of memory; the every-minute job started PowerShell and PHP 60 times an hour (about 4 seconds of work and 66 MB each time).

**What changed**
- **Desktop shortcut "SocialMedia Manager"** starts the app (about 2 seconds) and opens it. The app **stops itself after 30 minutes without use**; while stopped it uses no memory or CPU. An open browser tab no longer checks for messages in the background, so it does not keep the app awake (new messages appear when a page is opened).
- **Daily jobs once a day** (account check and backup) at 09:00 through one Windows task, or as soon as the laptop is on after a missed 09:00. They no longer run every minute. Each job runs directly, so a late start still does all of them, and a backup problem does not stop the account check.
- The Windows tasks **Server** and **Tick** are removed by the new install; only **Daily** remains. It never wakes the laptop and has a 1-hour limit, so a long backup no longer delays anything else (this was a deferred item from the foundation review).
- The status card and `smm:doctor` now say when the **daily jobs** last ran (orange after 26 hours).
- For posting (next build plan), the plan is a one-time wake-up at each approved Instagram/LinkedIn post's time instead of a job every minute.

**Checks**
- 67 tests pass, including: a page visit records use, the `/up` health check does not; the app stops at exactly 30 minutes without use, not at 29; `smm:daily` run late (11:23 after a missed 09:00) still checks accounts and records the run, and keeps going without a backup password; the wording for minutes, hours and days; no job is scheduled every minute.
- On the Dev copy: start → the app and its watcher run; daily jobs → "Daily jobs ran less than a minute ago"; stop → nothing left running; with a 1-minute limit and only `/up` checks, the app stopped by itself after 83 seconds. All scripts parse in Windows PowerShell 5.1 and are plain ASCII.

**To do on App after merging:** update App, then run `install-tasks.ps1` (one Windows prompt): it removes Server and Tick, adds Daily, and puts the shortcut on the desktop.

**Commits:** see the branch `feat/sm-007-on-demand`; docs: this entry.

**Where:** Dev — done. App — after the owner merges `feat/sm-007-on-demand`.

---

## SM-006 — Daily encrypted backups and the USB reminder (14 Nov 2026)

**Tracker:** #25 (and #14: the USB copy is the owner's task).

**What changed**
- A **Backups** page (left menu) with three buttons: **Back up now**, **Set backup password**, and **I copied Backups to my USB drive today**. It shows the last backup, the folder, and plain warnings.
- Once a day (checked every hour, so a laptop that was off at night still gets its backup later) the app saves a zip of the data folder: the database (a consistent copy, even while the app runs), the settings file with the app key, and all photos and videos. Every file in the zip is locked with **your backup password (AES-256)**. The newest 14 backups are kept; older ones are removed, and nothing else in the folder is ever touched.
- You type the backup password in the app; it is stored encrypted and Claude never sees it. Without it nobody can open the backups.
- A **Backups** card on the dashboard and the Backups page warn when: no password is set, the last backup failed, there has been no backup for 26 hours, or the USB copy has not been confirmed for 7 days.
- `smm:doctor` warns when no backup password is set.

**Why:** your data lives only on the laptop; the plan keeps daily encrypted copies there and a weekly copy on your USB drive.

**Checks**
- 53 tests pass, including: the zip holds the database, settings file and media, and a file cannot be read without the password; the backed-up database passes SQLite's integrity check; with 16 backups plus other files, only the 2 oldest backups are deleted; no password → clear message, nothing written; a backup 2 hours old → skipped; a successful run records the file name and clears the old error; the USB reminder is due when never confirmed or 7+ days ago; the password must be 12+ characters and typed twice the same.
- Opened in Edge on the Dev copy: the dashboard shows the status and Backups cards; the Backups page shows the buttons and warnings with no script errors.

**To do on App after merging:** set the backup password (you), then **Back up now** once and check a zip appears in `D:\Pravin\Moggi\SocialMedia_Manager\Backups`.

**Commits:** see the branch `feat/sm-006-backups`; docs: this entry.

**Where:** Dev — done. App — after the owner merges the branches in order (`feat/sm-002-panel` … `feat/sm-006-backups`).

---

## SM-005 — Timed jobs, the status card, starting with Windows (14 Nov 2026)

**Tracker:** #16.

**What changed**
- **Update and start.bat** in the App folder: double-click it to bring in the changes you approved on GitHub, update the app and its database, restart it and open it in the browser. It lists the changes and asks before installing, and stops without touching anything if the App folder has local changes.
- Two Windows tasks (installed once from the App copy, one administrator prompt): **Server** starts the app at `http://127.0.0.1:8090` when Windows starts and keeps it running with no time limit; **Tick** runs the timed jobs every minute (posting at the set times later, the daily account check now). They run without a window and without storing your password, and they never wake the laptop.
- A **status card** on the dashboard: Live or Dry run, when the timed jobs last ran (orange if more than 3 minutes ago), and the data folder.
- `smm:doctor` now also says when the timed jobs last ran.
- Scripts: `start.ps1` (refuses if another program uses the port), `stop.ps1` (stops only this copy's server), `serve.ps1`, `tick.ps1`, `install-tasks.ps1`, `update.ps1`.

**Why:** posts must go out on time without opening anything, and updates must be one double-click.

**Checks**
- 40 tests pass, including: settings and encrypted secrets; the heartbeat records the time; the heartbeat is scheduled every minute; 2 minutes is fresh and 5 is stale; the card shows "Dry run: nothing is posted" and "Timed jobs ran 1 minute ago"; the self-check warns when timed jobs have not run.
- Scripts run on the Dev copy: start → the app answers on port 8091; start again → "already running"; tick → the self-check shows "Timed jobs ran less than a minute ago"; stop → the port is free with no PHP left running; another program on the port → "Port 8091 is used by another program"; update on a branch other than main → refused. All scripts parse in Windows PowerShell 5.1 and are plain ASCII.
- Found and fixed: Windows PowerShell 5.1 treated PHP's normal start-up message as an error and stopped the server; the scripts now let Windows handle the output.

**Still to check on App after merging:** install the tasks (one Windows prompt), confirm the Server task has no time limit, the app opens at `http://127.0.0.1:8090`, and the status card turns green within 2 minutes.

**Commits:** see the branch `feat/sm-005-startup`; docs: this entry.

**Where:** Dev — done. App — after the owner merges `feat/sm-002-panel` … `feat/sm-005-startup` in order.

---

## SM-004 — Encrypted store for account access (14 Nov 2026)

**Tracker:** #17.

**What changed**
- A **Connected accounts** screen per brand lists each Facebook Page, Instagram account and LinkedIn company page with its state: Connected, Access expires soon, Access expired (reconnect), or Problem (reconnect). Each can be **disconnected** (the app forgets its access; published posts stay online). Connecting accounts comes with the Facebook/Instagram and LinkedIn steps.
- Account access (the networks' tokens) is stored **encrypted** with the app key and never shown in lists, exports or logs.
- Every day at 09:00 India time the app checks each account. When access is about to expire (7 days) or has expired, a message appears under the bell, once per change.

**Why:** the tokens can post as the business; the plan says they are encrypted and that the app warns before access runs out.

**Checks:** 29 tests pass, including: the database never holds a token in plain text; tokens are left out of any list or export of an account; the daily check marks an account expiring 3 days ahead and sends exactly one message even when run twice; each brand sees only its own accounts; the six expiry cases (none, passed, 3 days, 30 days, a problem stays a problem, fine again after reconnecting).

**Commits:** see the branch `feat/sm-004-accounts`; docs: this entry.

**Where:** Dev — done. App — after the owner merges `feat/sm-002-panel`, `feat/sm-003-brands`, then `feat/sm-004-accounts`.

---

## SM-003 — Brands, starting with Moggies International (14 Nov 2026)

**Tracker:** #15 (app skeleton: brands).

**What changed**
- Every screen now works inside one **brand**. Moggies International is the first; the app opens straight into it (address `/moggies-international`).
- Another business can be added from the brand menu at the top left ("Add a brand"), for example Moggies Export Services. Each brand will have its own accounts, posts and numbers. Names must be different.
- "Brand settings" holds the brand's name and the time zone used for post times and reports (Asia/Kolkata by default).

**Why:** the owner may add accounts beyond Moggies later; building brands in from the start avoids reworking every screen.

**Checks:** 19 tests pass, including: the app opens on Moggies International; adding "Moggies Export Services" creates it with the address `moggies-export-services`, the India time zone, and the owner attached; a second brand with the same name is refused; a brand the owner isn't attached to answers "not found".

**Commits:** see the branch `feat/sm-003-brands`; docs: this entry.

**Where:** Dev — done. App — after the owner merges `feat/sm-002-panel`, then `feat/sm-003-brands`.

---

## SM-002 — The app's screens, this laptop only, no login (14 Nov 2026)

**Tracker:** #15 (app skeleton; brands follow in SM-003).

**What changed**
- Filament 5.11 (with Livewire 4.4) gives the app its screens at the app's home address. The header shows the Moggies International mark on a white plate with the name as live text and "SocialMedia Manager" under it; Moggies blue (#1b4c86) for buttons and links. A bell for in-app notifications.
- On the laptop, any request from another device (for example a phone on the same Wi-Fi) is refused, and the owner is signed in automatically, so there is no login screen. When the app moves online (Phase 4) the normal login takes over.
- `setup.ps1` now writes `.data-dir` before installing packages, so a fresh copy (a new laptop) needs only the code and this script. Found while creating the Dev copy: Composer's last step could not run without a data folder.
- Dev copy created: `D:\Pravin\Moggi\SocialMedia_Manager\Dev` (branch work, dry run) with its own `DevData` folder.

**Why:** "local first, no login for now" from the plan, with the brand rule (mark on a light plate, live-text name).

**Checks**
- 15 tests pass, including: opening the app from the laptop shows the dashboard signed in as the owner; a request from 192.168.1.20 gets "forbidden"; in hosted mode nobody is signed in automatically; the header shows the company name and the logo's alt text.
- Opened in Edge at desktop and phone width: dashboard, brand header, no login form, no script errors.
- Found and fixed while testing: Laravel moves its login check ahead of other steps, so the automatic sign-in had to sit right after the session starts.

**Commits:** `e989797` (setup fix), `688dd3f` (screens); docs: this entry.

**Where:** Dev — done, checked in the browser. App — after the owner merges `feat/sm-002-panel`.

---

## SM-001 — Tools, the Laravel skeleton and the data folder (14 Nov 2026)

**Tracker:** #2 (tools, done), #4 (project and folders).

**What changed**
- The owner installed PHP 8.5.12 (winget) and Composer 2.11.2 (`D:\Tools\ComposerSetup`). Claude switched on the PHP extensions Laravel needs (exif, ftp, fileinfo, gd, intl, pdo_sqlite, sodium, sqlite3, zip), raised the upload limit to 200 MB, and backed up `php.ini` as `php.ini.bak-20261114`.
- Laravel 13.42 project in `D:\Pravin\Moggi\SocialMedia_Manager\App`, Git branch `main`.
- Data lives outside the code: the git-ignored `.data-dir` file names the folder (`..\Data` for App). The settings file (`.env`), the database (`database.sqlite`) and Laravel's storage are there. Nothing from it can reach GitHub.
- `php artisan smm:doctor`: checks PHP, extensions, the data folder, the app key, database updates, encrypted-backup support and the publish mode.
- Live posting is allowed only in the folder named `App`; any other copy runs in dry run.
- `scripts\windows\setup.ps1`: first-time setup of a copy. Running it again keeps the existing app key.

**Why:** the plan's "local first" and "data security" decisions: the code is backed up on GitHub, your data never is.

**Checks**
- 11 tests pass (`php artisan test`), including: a `.data-dir` written by Windows PowerShell with a BOM still works; a data folder inside the code folder is refused, whatever the letter case; live mode is refused outside the App folder; the self-check fails when a database update is waiting.
- App set up with `-PublishMode live`: self-check all OK. A second run keeps the same app key. `git status --ignored` shows `.data-dir` ignored and no data files listed.

**Commits:** code `c95c021`; docs: this entry.

**Where:** Dev — not created yet (next step). App — set up, self-check all OK.
