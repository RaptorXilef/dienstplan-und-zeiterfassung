# Changelog

## [0.16.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.15.0...v0.16.0) (2026-12-31)

### 🚀 Features

* **absences:** add direct pending request decisions in annual calendar day dialog ([28e25ac](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/28e25ac0237816441765b960b4fcc56bdcb5a578))
* **absences:** add lead direct absence recording with four-eyes confirmation and 12-month ... ([bdc372c](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/bdc372cd5eed945212869c1df99eb5b883d2bd42))
* **ci:** add verify-phase and smart fix runners ([62d50da](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/62d50dadf1a3641d6984a40fe3b0b525f4fa74e3))
* **ci:** add verify-phase runner and streamline agent quality workflow ([22994b9](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/22994b98357753ad6760e1c991d9bff489b723f1))
* **governance,absences:** centralize lead approval and add 3-tier quota hierarchy ([45ac68e](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/45ac68ec7bb558537471837796a7e09c9b179910))
* **time-tracking:** add alert acknowledgments, default presence filter, and lazy-load ... ([178e6d3](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/178e6d31304d0df3dfd1cf6ec231aa19d76e00e2))
* **time-tracking:** add contractual weekly target fallback, extra-day overtime, and ... ([da3d0a8](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/da3d0a818a8b7cc3bdfc4c5888b66f918c12a3a7))

### 🐛 Bug Fixes

* **concurrency,mail,db:** harden transactions, row locks, mail outbox, caches, ... ([75a48b8](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/75a48b81f209f12bd5a09ad2215978a3956b8098))
* **domain,ees,concurrency:** resolve pre-1.0 audit findings RB-01..03, H-05, M-01/02/04, L-02 & ... ([068efff](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/068efff9da867842c43ca97488a7198a5496140e))
* **domain,payroll:** harden ArbZG/JArbSchG math, tracked-time parity, and Phase 29B docs ([71a8668](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/71a8668764fd1986182f8d60462c32e8ca9eacff))
* **domain,reporting,schedule:** resolve 5 Phase 28C delta-verify findings pre-1.0-rc.1 ([dc6d16b](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/dc6d16b22da34b86ede7aa694ea013f2acb53b1f))
* **ees,mobility,rollover:** harden EES history, mobility lifecycle and year rollover (Phase 29C) ([d6a4608](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/d6a4608d0a749347b9fd56daf3899fbf5fc0c03b))
* fix fix-smart.php ([461877b](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/461877b5f9ab344385d21059e8718102c9d328fd))
* **frontend,kiosk,pdf:** complete Phase 29F stage-4 hardening, live kiosk fixes and Phase 29 docs ([bf49226](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/bf4922695a19407c80e4f0e7f8f11271a6831925))
* new LICENSE ([c333de6](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/c333de62171d366111aef775745da097447c3379))
* php scripts ([5e5ee5f](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/5e5ee5f1439f7ee7a7adbca3003012300c1ae041))
* **schedule,automation,absences:** harden schedule engine, swaps, area publishing, ... ([fc78199](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/fc78199ed38191c1031e1fb8452d12c32d6f4ae2))
* **schedule:** enforce employment date interval in weekly schedule (30F-Fix) ([39a780d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/39a780d2da47569013f045e98b0e1dc502444ef6))
* **security,dsgvo:** harden Art. 9 DSGVO, SSRF, RBAC, re-auth, encryption and rate limits ... ([d03493e](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/d03493e16d359f856c8dc897dfe0649c736af47e))
* **security,rbac,crypto:** harden field encryption, auth/RBAC boundaries, ... ([939c705](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/939c7054832ecd4c1269ac08aec75119a970b5b2))
* **security,schedule,perf:** harden kiosk PIN setup, weekly PDF RBAC, planning logic, ... ([b8b24ea](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/b8b24ea0b262d1074f178f62698b93880766fa8b))
* **staff,reporting,frontend:** resolve Phase 30A bugs, unify staff distribution form and sync docs ([f0d924e](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f0d924e868e0ae095d007a3cc163d6a353247501))
* **staff:** sync staff across overlapping planning years and ISO week 53 ([ae9d376](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/ae9d37636f9bb29a6ee04c8ac7375c4610a53a46))
* **time-tracking:** allow post-midnight checkout for split shifts and >16h yesterday punches ([deb65d2](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/deb65d2c048cf56fc2be20c1168b191aba4845f5))
* **time-tracking:** guard explicit yesterday checkout against today overlaps and ... ([8006a88](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/8006a88bbfe4ecb4371e8e053ab1820718fecbfa))
* **ui,a11y:** harden schedule matrix contrast and global WCAG 1.4.11/1.4.3 tokens ([2e23a45](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2e23a45b1c4cea2c618068f71f46538890fd5292))

### ⚡ Performance

* **scripts:** add live progress streaming, noise filtering, and cache hygiene to QA runners ([1ca292d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/1ca292dbdb111cd8eb82ac27816440311986e788))
* **scripts:** harden live streaming, shutdown cleanup, and pcov/xdebug guards ([eb190ac](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/eb190ac3821216c06ed96fe63b20f28534eb1ba6))
* **tests:** speed up local test and quality-gate runs with SQLite template copy and Xdebug guards ([797a6fa](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/797a6fa6b8e993ad5bd245099e4ae67001a8b3b8))

### 🧪 Tests

* **governance,absences:** align carrier access test, add quotas E2E and sync migration ... ([a5d01d1](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/a5d01d1ca0d279733cca8bb341ed723b0fa6ce82))

### 📚 Dokumentation

* **readme:** add GitHub README with docs index, setup, and license ([ab5e2d0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/ab5e2d066ef363c3773b2206096d73e9b017a03d))
* **todo:** close stale archive headers and mark kiosk enforcement post-1.0 ([fefb9e5](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/fefb9e50d1341690e531f6cde2c90af67b1fb243))

### 🧹 Chore / Maintenance

* **ci:** allowlist gitleaks test dummies, enable verbose scan, and format nested md in fix-smart ([8f3a171](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/8f3a171dbf8b5cc2d1becd07d874b9ee765bc138))
* update composer Pakete ([eb56b43](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/eb56b43c394226a83a61e4af336e27604d254f0d))

## [0.15.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.14.0...v0.15.0) (2026-12-28)

### 🚀 Features

* **admin,reporting,ux:** harden phase 26D step-up, dialogs, 3-tab mail, filters & docs ([da484de](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/da484de544d81cde645ce6952793054f345c01a6))
* **facility,staff:** add time-only profiles, cross-facility links, live presence opt-in, ... ([0b99c8e](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/0b99c8e8f3ec6f0346a944336947a3ac447df18d))
* **navigation:** implement additive 3-level role sidebar and declutter app shell ([b3180d0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/b3180d03058bce6a2b053dc8c4e192f5da52459c))
* **reporting:** add all four role cockpits with live presence and O(1) rollups ([93b5dd4](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/93b5dd442bace1187ec71b84cf612c87c0c0d2c1))
* **time-tracking,reporting,kiosk:** harden kiosk flows, EES safeguards, overview filters, and ... ([24305a8](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/24305a852760f42189a3d03e7340c23324a09246))
* **ux:** polish nav, terminology, releases, kiosk, calendar, auth, support, deploy (phase 27A) ([9b1b64f](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/9b1b64f301ccecd567a36fc29fcf7fcbf99749b1))

### 🐛 Bug Fixes

* **persistence,automation:** migrate ORM QueryBuilder to SortDirection and ... ([6c9da49](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/6c9da49991589a411d4f18a9e0df10510313ed1a))
* **schedule,reporting:** enforce A4 landscape schedule print, expose DSGVO-safe ... ([f6b793a](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f6b793a99e736ed0fe26cc7fa535aec8a307847e))
* **schedule:** prevent false Fixiert badges, enable cell release, and compact live warnings ([c9ccf27](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/c9ccf2723a6f2617e6f4a8fc010a6fd834a1bf9e))

### ⚡ Performance

* **persistence:** add request-scoped repository memoization and tighten N+1 query budgets ([82ed0d3](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/82ed0d3eb770c2c17169345ed0f0c55356f7f56e))

### ⚙️ Refactoring

* **ui:** consolidate table row dialogs outside <td> and add responsive ... ([5452109](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/5452109410e869c5dac4ed6c58d7de090ed3c30f))

### 📚 Dokumentation

* **roadmap:** add phase 26 (additive role navigation, cockpits, UX) and phase 27 (P3 polish) ([d7d6f15](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/d7d6f1568adcb5515c5635d4269e00ad5ffe630a))
* **roadmap:** add phase 26 (UX, safety, additive sidebar) and phase 27 (P3 pre-1.0 polish) ([d1b0701](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/d1b07019087f9ea0600f80a0c94b4158268590e7))
* **roadmap:** add phase 26 project-wide UX and safety refinement plan ([ce4f47e](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/ce4f47ef68c2994fa8b328affbe27e1721ec0343))
* **roadmap:** add time-only staff profiles and decoupled personal context to phase 26 ([bf8b5ed](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/bf8b5ed72e4730f13a3e1d2cd49823f2df689c98))
* **roadmap:** split phase 26A into 26A-1/26A-2 and refine employee cockpit and time-only profiles ([92a35f0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/92a35f0415202d88c795934f13758ec132723ef1))

## [0.14.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.13.0...v0.14.0) (2026-12-27)

### 🚀 Features

* **automation:** streamline rule studio into 5 tabs with unified fairness limits and unsaved guard ([6e05ed2](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/6e05ed2b8f46038ca5bffa09ca955fdc92b737ae))
* **shift-planning:** simplify weekly schedule UX with priority traffic lights, 3 modes, ... ([674ce30](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/674ce30aa8d57a77d26dc4cd186ce9ac3cf9336e))

### 📚 Dokumentation

* **roadmap:** archive completed phase 24 and add phase 25 UX plan ([8eb76b0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/8eb76b03d8c109bbb31297ebb138b90932715584))
* **roadmap:** archive completed phase 25 (schedule and rule studio UX cleanup) ([546d2d4](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/546d2d4e6af92eac5dc47aff69f98dfbdcc162de))

## [0.13.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.12.0...v0.13.0) (2026-12-27)

### 🚀 Features

* **automation:** add unified rule studio, rule templates, and flexible rolling periods ([d17b4d4](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/d17b4d4ddb535659271691ca3c19944d4777bac8))
* **automation:** complete Phase 24D with seeded reroll, rolling roster mode, live adjustment, & ... ([f01a329](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f01a329af2c8d4b887bd7d87ad59187e711e4b6e))
* **shift-planning:** add 4-mode shift swap and facility/staff time templates (Phase 24B-1) ([05edfd3](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/05edfd3054f9522b2e1caacb71afb7cc86c9fad7))
* **shift-planning:** add live coverage lights, fairness counter, ghost hints, and ... ([92af063](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/92af0630aa901492fe917fd336c8d729d763cbdd))
* **shift-planning:** add Phase 24A planning workspace foundation ([ee88d03](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/ee88d03b4aa058e57e37e199d4486adce1a87a87))

## [0.12.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.11.0...v0.12.0) (2026-12-26)

### 🚀 Features

* **reporting:** complete phase 23-2 EES PDF, bulk, print, audit-log, and docs ([de727df](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/de727dfaf12f2392f9e8bbf3641ae0ff69a61580))
* **timesheet-ees:** add free EES monthly timesheet signing and visibility policy ([db45e8b](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/db45e8b4d536ada00991f0ffadb6482fe612f141))

### 🐛 Bug Fixes

* **qa:** isolate ParaTest SQLite workers at runtime and stabilize E2E Axe audits ([f442dc3](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f442dc30fee9e9931ec217c78e6323d5d9d0e97c))

### ⚙️ Refactoring

* **qa:** upgrade PHPStan to level 8 with dead-code detection (phase 18C-1) ([b71ed57](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/b71ed57ba7f0970827898dff947b05fdae566fce))

### 👷 CI/CD Configuration

* **deps:** bump actions/upload-artifact from 4 to 7 in the actions group ([ed73e69](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/ed73e69630218445c29a5f410714bcd992c90766))

### 🧪 Tests

* **qa:** complete phase 18C-2 with deprecation rules, N+1 query guards, ... ([296b688](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/296b688c2a20213d009253ed982ab997c2b78a81))

### 📚 Dokumentation

* **roadmap:** archive completed phase 18 (QA waves 2 and 3) ([03f4bfb](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/03f4bfbb49a80c8d62b18fdc630623430034e85a))

### 🧹 Chore / Maintenance

* **qa:** add sequential check-release runner, pin infection constraint, and document quality gates ([48b8152](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/48b81522d765d91c53a4d4af822bef08764250df))
* update composer and npm Pakete ([248e3f5](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/248e3f5ffdd917adb12685e858de56047fda9ee9))

## [0.11.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.10.0...v0.11.0) (2026-12-25)

### 🚀 Features

* **branding:** add carrier and facility alpha-PNG logos with GDsecurity & web/print/PDF integration ([c89e0cb](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/c89e0cb4cc5a5fff729bd1ba2730a844c9d36a0d))
* **reporting:** add 3-level function overview with PDF export and fix single-logo slot placement ([984a1f2](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/984a1f2eebeb109b8e0d727005eb44573f02e11f))
* **support:** add admin notification silence, internal support ticket system, and ... ([4d97cd1](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/4d97cd1c4b7628b4c507d21de09b4205789927de))
* **support:** add originating route prefill, two-way ticket chat, self-resolve & own-ticket filters ([4add6f4](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/4add6f4c83439ee6f31e90c33a392fd785e1c68c))

## [0.10.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.9.0...v0.10.0) (2026-12-25)

### 🚀 Features

* **approvals:** add configurable lead approval chain with targeted notifications ([20e8864](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/20e88640de52edbebcf119a36c05735be03ecfd7))
* **identity:** add optional ROLE_REGIONAL_LEAD, enforce account hierarchy, and ... ([1ee20e8](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/1ee20e839332487d212de46277526cc44671a32f))
* **mobility:** add intra-organization transfers, secondments, and seamless role promotions ([2c5fece](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2c5fece8dcedb8657b0c31ae4c79a03955371542))
* **terminology:** add global 3-level terminology catalog and per-organization custom labels ([bada4be](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/bada4befe8fb2b6cdfabc8d7c97068287ae50fda))

### 📚 Dokumentation

* **roadmap:** add section 21C for admin notification silence and internal support ticket system ([e98078e](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/e98078e46773ecd89c3ff0afaef0a07cb9519a82))
* **roadmap:** archive completed phase 20 ([0ea292d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/0ea292dff72703e79610ebb1ad4b3fb10460d59d))

## [0.9.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.8.0...v0.9.0) (2026-12-25)

### 🚀 Features

* **mail:** add mail outbox queue, rate limits, tenant crons, step-up reveal, and operations guide ([88a4378](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/88a43783a24ea4dba5be92ac3707acf9a1484091))
* **mail:** implement email change double-opt-in, strict system mail fallback, and mail RBAC ([3b7bf54](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/3b7bf54ed2b060b530699bdee29445e5a453a6fa))

### 📚 Dokumentation

* **roadmap:** archive completed phase 19 ([2dfc8fe](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2dfc8fe5646d68b80cca2276b474794737a77920))

## [0.8.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.7.0...v0.8.0) (2026-12-25)

### 🚀 Features

* **theme:** implement CSP-safe zero-FOUC 3-way dark mode with DB and cookie persistence ([fb8396d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/fb8396df5fda75419a20a37ffae30ec64a43291c))

### 🏗️ Build System

* **e2e:** install Playwright and axe-core dev dependencies and document Chromium setup ([caaff32](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/caaff32aac5b7b09e291a972a546f8392f17338d))

### 🧪 Tests

* **e2e:** add Playwright Chromium E2E, WCAG 2.1 AA axe suite, mobile/ARIA fixes and docs ([4d32381](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/4d32381778d3c4ae9e63ada708793e5e36ab2609))
* **frontend:** add native node --test unit tests and 19/19 quality gate (Phase 18A) ([2573e4f](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2573e4ffddff568a1ff5d8e629605f3ef8e6b157))

### 📚 Dokumentation

* **antigravity:** generalize npm and composer allowlist regex patterns ([8c16cc5](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/8c16cc5b24f2716525383d1fee86c08a401c62b0))
* **roadmap:** archive completed phase 17 ([dcd1d56](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/dcd1d56313f7b867054f6516ed1f08b08252358f))

## [0.7.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.6.0...v0.7.0) (2026-12-24)

### 🚀 Features

* **navigation:** add expandable 2-level sidebar sub-menus and sync Phase 17B docs ([4043b56](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/4043b568f50ec2fa3e5fd17dc7a31db745278c1b))
* **onboarding:** add direct staff login onboarding and explicit fictional email mode ([a96f9ed](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/a96f9edec28d0c052dcc5e9a931c84029648a421))
* **schedule:** add simple noticeboard view and A4-landscape weekly schedule PDF export ([78ee884](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/78ee884b51b4333389230eb5a8ac0b59e2ead7b2))
* **schedule:** redesign Wochenplan and Mein Dienstplan views (Phase 17D) ([f0c17b5](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f0c17b5c1159e2b18d8667952ecfd0e7a867ac3e))
* **security:** add configurable server-enforced idle timeout with live countdown and multi-tab sync ([9148958](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/914895839f7573f169e91972617ff73377acb903))
* **ux:** add guided staff onboarding wizard, edit tabs, and harmonized settings explanations ([8b6a800](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/8b6a800555cd440b83de3d78b1c9c69bb1dddee5))
* **ux:** harmonize admin, carrier, account, mail, and code settings (Phase 17C-2) ([3aca005](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/3aca00587083b1c29143c05856829478f723cac3))

### 🐛 Bug Fixes

* **ci:** fix rector nullsafe check, mariadb serverVersion, and locked security audits ([2f4a1e3](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2f4a1e3a7d3ce41f03bd7c0ed3db0cd022f1c461))
* **migrations:** reset DBAL nesting level after MariaDB migrations and neutralize hosting docs ([fab27e4](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/fab27e408f311f5a6f5c52113a54c913e6627096))

### 🏗️ Build System

* **qa:** add QA wave 1 guardrails, MariaDB parity, CI audits, and docs sync ([26bbd4b](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/26bbd4b569d63f8542dd6c429af8ccb5273d186c))
* **twig:** add twig-cs-fixer with 2-space config, clean templates, and update CI/docs ([bc57a81](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/bc57a814ecf117d602e0c439653fcb791edf0fef))

### 📚 Dokumentation

* entfernen vom Wort IONOS ([6fef5b6](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/6fef5b6bbb25ea314edfab103439dfb73431d887))
* **mcp:** document Serena MCP setup and add LSP usage rule to GEMINI.md ([1cde659](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/1cde659d8c3f15ebb5c16f09b533fa289f2bbd0f))
* **roadmap:** add phases 19-22 for mail 2.0, org hierarchy, logos, role overview, and e-signatures ([f19edca](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f19edca23fcafaeab6fcbff13faf329332ccbb22))
* **workflow:** tighten GEMINI.md rules, archive roadmap history, and fix architecture doc ([f1cc3cf](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f1cc3cf0f2f412b651aa43a69c62fc82d83a9517))

### 🧹 Chore / Maintenance

* **hosting:** enable Doctrine schema editor API and neutralize IONOS references ([56f526a](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/56f526a0012ec0b58d15624422354218b363982c))
* **security:** add .gitleaksignore for verified test fixtures and enable verbose CI scan ([c01785a](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/c01785aedbcd181aa3cc585b2015d51323bbf396))
* **vscode:** add Twig language support and Emmet mapping ([da2373d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/da2373d2731d4cf2061670ed2c430ac507ed2612))
* **vscode:** clean up, group, and document workspace extensions ([b4bccc1](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/b4bccc14c580ef5b1e70b74949949e8675e471f4))
* **vscode:** streamline workspace extensions, settings, and quality-gate tasks ([db24c59](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/db24c59c8b5d31c755873899f85407d868140d6a))

## [0.6.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.5.0...v0.6.0) (2026-12-22)

### 🚀 Features

* **absence-requests,reporting:** add timesheet Option A start-date guard, full-year ... ([c8dd9b5](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/c8dd9b5a62f385d4ce42975c5a5430a255aba0f4))
* **absence-requests:** refine hub UX, lock duplicate requests, and auto-override absences on ... ([2a27105](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2a27105fd678c64d55efe69d95c232a1588099f5))
* **absences:** add configurable AZV/RT/BU accounts and requestable custom codes with ... ([d2a72e1](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/d2a72e112f1f472acc738fc447813e3125552127))
* **identity,flextime:** add role-based post-login start pages and 3-tier flextime model ([0821b28](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/0821b28c84d0d3d0b10aeff883dda95ae2a1f0bc))
* **reporting,time-tracking,schedule:** multi-block audit fixes, open-punch warnings, ... ([7325d8d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/7325d8d6b9755f2244ae87c0d0cac76dc7e219e8))
* **reporting:** add LOGA-style personal, management year/month calendar with 2-track SVG timeline ([ffe9ef2](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/ffe9ef2ff3f7b7007c031f729cf0f3e52d70253b))
* **reporting:** fix tracked-time precedence, 1-page A4 timesheet, bulk PDF, and remarks guard ([662ba0e](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/662ba0e1c7b32e62811b4b0c2a3d343b36f78731))
* **swaps,time-tracking,notifications:** relocate time correction with live day preview, add ... ([6ccab6d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/6ccab6d433ef4ead541e026c7a1238d188d5631b))
* **time-tracking,staff:** fix hybrid flextime form bugs, add per-segment remote work workflow ... ([7f40e42](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/7f40e4227967f283470d7052332cc2ad04ba98c0))
* **time-tracking:** add overnight cross-midnight time tracking, 16h shift window, ... ([82d65e8](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/82d65e889f37a253d224f51d3c52c0e162d6850b))

### 🐛 Bug Fixes

* **time-tracking,reporting:** disable auto-break deduction on tracked time and ... ([d40c0a5](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/d40c0a567a0265846137402966d3cb67b2ddcd6c))

### 🧹 Chore / Maintenance

* disable auto ftp upload on release ([a1b2837](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/a1b283784057e7d0557c10f743a31af48a4570c7))

## [0.5.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.4.0...v0.5.0) (2026-12-21)

### 🚀 Features

* **reporting:** add hardened server-side PDF export via dompdf for all four reports ([31fbefb](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/31fbefbcbffa98990be5c5120cbaefed2f03b4b5))
* **ui-shell:** introduce Variant A design tokens and role-separated app shell (Phase 15A) ([5521c35](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/5521c354d52247603837817dd9ee008c20c213f1)), references [#2b5b84](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/issues/2b5b84) [#2f7a5a](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/issues/2f7a5a)
* **ui:** finalize Phase 15E mobile ergonomics, Kiosk Variant A harmony, print/A11y audit, docs sync ([1873682](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/18736825e2afe882e148380e143779702d205b82)), references [#2b5b84](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/issues/2b5b84) [#f4f6f8](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/issues/f4f6f8)
* **ui:** implement phase 15C Full-HD schedule matrix, release calendar bulk bar, capacity calendar ([1a64ae9](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/1a64ae9cd689fcaeaeb81e97a15d490ecedcd1fc))
* **ui:** implement Phase 15D UHD settings ergonomics, inheritance badges and accessible sub-tabs ([4a2726b](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/4a2726b47ed3a1ec5b16fd9e68caf3985b241393))
* **ui:** unify Variant A visual tokens, 14C badge variables, & modernized overview hubs (Phase 15B) ([8e9c404](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/8e9c404e73d03972f121dfd095a6ddc87b7f0ae2))

## [0.4.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.3.0...v0.4.0) (2026-12-21)

### 🚀 Features

* **export:** remove live file_zip mode and add modular AES-256 ZIP data export ([b5e9b10](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/b5e9b108de580597439f19c7604a0eca51b13320))
* **security:** add selective AES-256-GCM database field encryption and legacy backfill ([90fe6d4](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/90fe6d41116034cb025e26eb59cf823a15e400f6))

### 🐛 Bug Fixes

* **qa:** resolve remaining PHPStan findings in tests for 15/15 check-all ([90dba99](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/90dba99f3a106f454b719ff0f940ff4055c09ce0))

### 📚 Dokumentation

* Einige Notizen zu AVV, TOM und Datenschutz hinzugefügt ([02755d1](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/02755d1eb649f1ac9bd69dc871849eafe5bb0191))

### 🧹 Chore / Maintenance

* **tooling,ci:** add unified check-all quality runner, htaccess validator and PHPStan extensions ([5e8dd1a](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/5e8dd1aa33f337c34151c2f6d09b209c74d9eac6))

## [0.3.0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/compare/v0.2.0...v0.3.0) (2026-12-18)

### 🚀 Features

* **automation,shift-planning:** add auto-schedule re-roll/discard with manual shift ... ([963ab0d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/963ab0d614b13fa18135852af59665eea8fd9a6d))
* **identity:** add admin email editing, 3-way planner model, crondriven account lifecycle retention ([2778bb4](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2778bb4cf35778dd7b0e8ad4cc10991f4a071159))
* **identity:** add CSP-safe 1:1 browser avatar cropper and unified GD WebP pipeline ([af6d359](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/af6d359c4c52c0281e32203830bcb89145d96f0a))
* **planning-reporting:** add multi-year planning and configurable annual cutoff date ([41af7c7](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/41af7c71e5473024f6802c539e63e237061f6fa3))
* **schedule-codes:** add configurable carrier and facility note/code templates, CSP badge ... ([2a35b99](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2a35b99c81b189dad0280e7513941e6bccbd133e))
* **shift-planning,notifications:** fix global mail status display and add 2-stage draft vs. ... ([ef8808d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/ef8808da6ac927e460177f0fb8431301ba0b25b6))
* **shift-planning:** add configurable DSGVO-masked email scopes for schedule publishing ([1a137ea](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/1a137ea970b6006898c91aa8fccb7953e59a5815))
* **shift-planning:** add optional manual-first weekend planning, read-only kiosk schedule preview ([2807059](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2807059cc608c842e1dd53ce9b24b8be306934c5))
* **shift-planning:** add release calendar bulk publish, toolbar rows, legends & fix Linux CI tests ([6f3ef25](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/6f3ef25e8b43fb45060e7c2704ccbe5da93b3813))
* **time-tracking:** add audit-safe manual overtime credits for facility management ([f32bbd8](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f32bbd822078e6a586a17e924930f223e2c767d7))

### 📚 Dokumentation

* fix 04-roadmap-und-workflow.md ([aac5113](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/aac5113ec5eee9ff01819bff449c16bf565d64ff))
* fix GEMINI.md and add antigravity rules ([bf21098](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/bf2109889e4a280280def0bd87e89d15efd79efe))

## 0.2.0 (2026-12-17)

### 🚀 Features

* **absence-requests:** add self-service absence requests, quotas, sick-leave wizard, ... ([db8ba93](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/db8ba93f6f4b15cdf13139ea33d1d27892b8d553))
* **automation:** add rule-based auto-scheduler draft generator and AutomationDomain guard ([5877ac5](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/5877ac5eb10b5807c2e2067b1f6002b4b8c28526))
* **automation:** implement shift types, staff qualifications, templates, rotations and ... ([510ff48](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/510ff48d0039cccf69090063fb445b5fc7bbe152))
* **dashboard:** add role-aware today dashboard, onboarding, mobile UX and ... ([903d7f0](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/903d7f0723c39421a5fbb25892f13cbaaec2e5cd))
* **domain:** implement framework-free shift planning calculation core ([54c4a0b](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/54c4a0b8246a473fc03e4ea2eaa9d6afae8afc44))
* **identity,facility:** add tenant isolation, authentication, security voters, and deptrac guard ([a998a68](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/a998a6881abff2ba2927909374ab5f1182e79000))
* **identity:** add configurable RFC 6238 TOTP, account self-service, and encryption key rotation ([40b5f9b](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/40b5f9bd612073baf58dbcc6fc7c9e72577dcc89))
* **identity:** add facility kiosk card PIN login and 1:1 profile avatars (Milestone 10C) ([39f1a36](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/39f1a363a9bbbf813ec010163036819139713eff))
* **identity:** add mandatory admin MFA with TOTP, recovery codes, and WebAuthn passkeys ([134fbb9](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/134fbb9cdde7d62320f02f483e6e0ae1b2389843))
* **identity:** add no-CLI browser setup wizard and step-up superadmin maintenance panel ([2832b5d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2832b5d11ae2266510a2adac27895c1748b59dbc))
* **identity:** add post-deploy migration API and browser fallback for shared hosting ([0e5d8e1](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/0e5d8e1e3326bd10ce802ecd2e295ce132c7c5f6))
* **identity:** implement 6-tier RBAC, carriers, permission groups, delegation and audit log ([d6b8557](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/d6b8557f97e90cd2c99f0b59e7f5a6b07b8de722))
* **kiosk,time-tracking:** add live work-time breakdown, /kiosk discovery with ... ([db2223a](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/db2223a5d464366b97f436e7244d70ccd0423f8d))
* **milestone-10b:** add multi-block shifts, employee timesheet notes, privacy ... ([408910c](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/408910cb600133f6659897f6cb1eb60122959e9a))
* **notifications:** add multi-provider outbound mail infrastructure and 3-tier settings ([e02776d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/e02776d6da0a49e8f7f17ded93ecd76c96eb7b80))
* **notifications:** connect outbound email triggers, schedule publish, self-service password reset ([59f5785](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/59f57851ff76868ca19c90b2308b9f5c1d8db977))
* **planning:** add shift swaps, sick coverage, 1-click fill-remaining, and monthly scheduler limits ([508c84a](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/508c84a870f3d78b7ea86c6e4978eb97fc9974f7))
* **reporting:** add reporting views, timesheet print layout and year rollover assistant ([3704dfe](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/3704dfe614ece711c8694cf29def30937b25601e))
* **schedule:** add structured day events, templates, employee self-entry, and ... ([35bb0d2](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/35bb0d2c0bce69291d36d6b7efdd958d13e5a86a))
* **security:** add strict CSP, HTTP security headers, idle session timeout, and ... ([593c566](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/593c5661781ef2539581256eb4abc35d4be52a2d))
* **security:** harden go-live legal pages, auth throttling, and Europe/Berlin timezone ([781a723](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/781a72367770d86afc4dea46639caeec793c705b))
* **setup:** Initialize Symfony 7.4 LTS and Vite 8 project foundation ([312294d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/312294df68ca19e8baff9271e17a94913985a805))
* **shift-planning:** add interactive weekly shift matrix with rolling calculations, live validation ([48f3857](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/48f38575992c4bf573528c681a27e11b7cdb04c4))
* **shift-planning:** support multi-token day notes, redesign day details dialog, and ... ([f608f59](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f608f593340d2ea9e9cc0c6eb0261b12aaa9d618))
* **staff-management:** centralize facility subnav, fix card badge overflow, and ... ([d6e19fb](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/d6e19fb3504134978b6753f3602e11902dd21242))
* **staff-planning:** implement milestone 8a extended staff contracts, flexible ... ([f1cb7e3](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/f1cb7e3a86af8cfdf9d6a5d7e58d675db18f9b19))
* **time-tracking:** add early check-in reasons, same-day billing adjustment within ... ([080a46f](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/080a46f9644ee9e128f7506c39b58e4e1b77808f))
* **time-tracking:** add early check-in reasons, same-day billing adjustment, ... ([c141ab5](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/c141ab58cbb350f265263fd1805afd7fb2e55daa))
* **time-tracking:** add optional live punch clock, immutable edit trail, and four-eyes confirmation ([812020d](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/812020d87fab465c43dea9045cc3522ca1528941))
* **time-tracking:** implement 3-tier time model, punch billing prompts, break grace, ... ([c1c358b](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/c1c358b5164fcbddbe35ab96d16766bac440a7a3))
* **ux,migrations:** fix schema drift, unify navigation, add dynamic facility types, ... ([bd416d6](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/bd416d6897e65cc5b1e028adbf1e2cca8400e929))
* **workspace,staff:** add dual-storage workspace engine and staff management slice ([c411dd8](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/c411dd84d7571e03c650892d66f270b42ac23474))

### 🐛 Bug Fixes

* **assets:** move custom icons to public/brand-icons and bind Vite dev server to IPv4 ([b2b8503](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/b2b8503bd7e603bb8c00a22c985b9e831231a9b6))
* **kiosk,auth,ui:** fix kiosk session wipe & passkey CSRF refresh, split favicons, redesign punch UI ([dd0ce29](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/dd0ce292d5bde577a9778f215e210dae77d96079))
* **kiosk,identity:** guarantee kiosk logout redirect, add normal login link, and harden... ([5f7d16b](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/5f7d16b6a42fceac90714b4a052970733ff9f4fc))
* **kiosk,rector:** handle expired CSRF gracefully, add idle kiosk auto-refresh, and ... ([aec434f](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/aec434fa3cf3b9588191507fbcaae9abe91b10de))
* **time-tracking:** toggle custom reason input for "Sonstiges" and parallelize tests with ParaTest ([cc12830](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/cc128301cab116190ac1dd9f0797ab705a898d2b))

### 📚 Dokumentation

* **handbook:** add structured German user handbook and developer documentation ([c5ec064](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/c5ec06465c1e87e611adde7bdfe9fa3c1e2d6700))
* Notizen hinzugefügt, grober Plan ([2a53a0a](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2a53a0a3ff8ce7d598e824e744b825f288a0735a))

### 🧹 Chore / Maintenance

* add rector to GEMINI.md and Composer scripts ([bd8c1ba](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/bd8c1ba4c6f57b6d71d676a3aea3908cdfa32d9f))
* optimize GEMINI.md ([eb9e9a8](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/eb9e9a8b0252ea4e6c34b4e41e5022cadf753804))
* optimize GEMINI.md ([13212ed](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/13212edaf97a8b9cc899afd00c432a8efca58922))
* update package-lock.json an composer.lock ([999cdc7](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/999cdc762e4cb8f553eab33cf59b874c825fa551))
* update package-lock.json and composer.lock ([2431a78](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/2431a785fbdbbf010aa978d480b5caf74dbcbfe4))
* Update release.yml and ci.yml ([0699bb6](https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/commit/0699bb693cf8a6b36b20c29532c27c11b2975fc3))
