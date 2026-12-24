# For agents working on the TDC Supply Room

This app is part of Toledo Dental Care's office apps and shares one look with the Dental Office Suite (the Lab Tracker and Office Tasks were Hostinger apps too; both are suite modules now, so this is the last standalone app). It stays a standalone app on Hostinger until phase 6 in `plan/PLAN.md`; the plan lives in MULLET156/dental-office-suite (`plan/`), and `sync` means `plan/prompts/0-sync.md` there.

## Design rules (read first)

- **Follow the shared design:** https://github.com/MULLET156/dental-office-suite/blob/main/plan/DESIGN.md, and compare your pages with the pictures in https://github.com/MULLET156/dental-office-suite/tree/main/plan/brand/reference
- This app's accent colour is **#1C3466 navy**. It is the only colour that differs from the suite. Base colours, status colours, fonts, header layout, status tiles, rows (solid status stripe, progress bars), search and Group by stay the same as in the suite's modules; on phones this app keeps its tiles as the bottom tab bar with More until it moves into the suite (DESIGN.md).
- Don't restyle on your own. A design change goes through the **Shared Design** agent or Ryan.
- `tdc-shared.css`, `tdc-shared.js` and `fonts/` are copies from dental-office-suite `plan/brand/` (DESIGN.md §9). **Never edit them here**; the Design check on each PR fails if they differ. Group headings use `tdc-gh`, toasts `tdc-toast`, dialogs `tdc-scrim`/`tdc-dialog`. Never load fonts from an outside site.
- Design for iPhones, iPads, Android phones and Android tablets (DESIGN.md §10): 44px targets on touch screens, 16px text fields, nothing under the notch or home bar. Also check 820 and 1180px wide with touch on.
- New screens reuse the existing pieces in this file (tiles, banner, search bar, Group by, rows, chips, progress bars, header buttons colour-coded by kind). Check them at 1400, 1100, 1000, 768 and 390px wide, in light and dark.

## Working on this repo

- The real site is https://supply.toledodentalcare.app (DNS at Cloudflare: a DNS-only CNAME to `supply.toledodentalcare.app.cdn.hstgr.net`; on Hostinger it's a parked domain of the site). The old address https://darkorchid-wildcat-385622.hostingersite.com still works and is what the Claude connector and paired extensions use. **Merging to `main` deploys it live**, and staff use it during clinic hours (Mon–Wed 8–5, Thu 8–2).
- Work on a short branch and open a pull request. Pull the latest `main` and check open PRs first so newer work isn't overwritten.
- **Merge as you go** (Ryan, 2026-11-16): merge your own PR as soon as your checks pass; don't wait for Ryan. Right after each merge, open the live site and check what you changed. If anything broke, revert the PR at once. Contract changes (`plan/CONTRACT.md` in dental-office-suite) still need Ryan's OK first.
- Keep the Claude connector (`mcp.php`: search_items, set_count, record_price, price_history and the rest) working whenever you change the app.
- Test locally before a PR: copy `config.sample.php` to `config.php`, set `DB_DRIVER` to `sqlite`, run `php -S 127.0.0.1:8000` in this folder, and use made-up data only.
- No patient data, passwords or keys in code, commits, issues, PRs or screenshots.
- Write for Ryan: plain language, with a short "How to test" section in each PR.
