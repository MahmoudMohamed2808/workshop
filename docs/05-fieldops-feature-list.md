# FieldOps — Final Feature List

**Field Service Management SaaS · Egypt-first, multi-tenant**

| | |
|---|---|
| **Backend** | Laravel 13 · PHP 8.3+ · MySQL 8 · Redis · Queues |
| **Admin Panel** | Filament v5 (back office, platform + tenant staff) |
| **Web (React)** | Official Laravel React Starter Kit — Inertia v2 + Fortify |
| **Technician App** | Offline-capable PWA (own front-end, IndexedDB + Service Worker) |
| **API** | Laravel Sanctum device tokens, versioned `/api/v1` |
| **Packages** | spatie/laravel-medialibrary (+ Filament plugin) · spatie/laravel-tags (+ Filament plugin) · spatie/laravel-pdf |
| **Timezone** | Store UTC · display `Africa/Cairo` per tenant |

---

## How to read this list

| Symbol | Meaning |
|---|---|
| `M` / `S` / `C` | **M**ust ship for first paying customer · **S**hould · **C**ould (later) |
| `1`–`5` | Phase. Phase 1 = MVP (a working single-tenant-capable workshop, already partly built) |
| `A` | Filament Admin panel |
| `W` | React + Inertia web (tenant staff web + public pages) |
| `T` | Technician PWA |
| `P` | Customer portal |
| `API` | Headless / integration surface only |

**Surfaces rule:** Filament owns all back-office data entry and configuration. React/Inertia owns anything a customer or the public touches, plus lightweight staff screens that must work on phones. The Technician PWA is a **separate application** — never build offline behaviour on Filament/Livewire (server-rendered, cannot work offline).

---

## Module map & dependency order

```
P  Platform & SaaS
└─ T  Tenancy & Organization
   ├─ E  Employees & Technicians
   │  └─ S  Shifts & Attendance
   ├─ C  CRM (Customers → Contacts → Sites → Assets)
   │  └─ A  Assets & Equipment
   ├─ B  Catalog & Bookings
   │  └─ W  Work Orders & Field Operations
   │     └─ I  Inventory & Warehouses
   │        └─ U  Procurement
   ├─ F  Financial (AR / Billing / Tax)
   │  └─ G  General Accounting
   ├─ O  Offline & Sync (cross-cutting)
   ├─ N  Notifications & Integrations
   ├─ R  Media, Reporting, Platform Ops
   └─ X  Customer Portal
```

**Phase 1 ships the vertical slice:** `T → E → C → B → W → I (simple) → F (invoice + cash) → O (jobs only) → R (media, PDF, basic reports)`.

---

# P · Platform & SaaS — المنصة والاشتراكات

*Who: FieldOps team only. Never visible to tenants.*

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| P-01 | Tenant onboarding — admin-created and self-serve signup | M | 1 | A | Creates tenant + owner membership + default settings + branch |
| P-02 | Tenant lifecycle — trial → active → suspended → cancelled → archived | M | 1 | A | Suspension blocks login, keeps data read-only |
| P-03 | Plans catalogue with feature matrix | M | 1 | A | Boolean / limit / enum feature types |
| P-04 | Plan prices per currency, billing interval, market | M | 1 | A | Historical price must not mutate contracted price |
| P-05 | Add-ons catalogue + prices | S | 2 | A | Sold per tenant, stackable |
| P-06 | Subscription lifecycle & billing periods | M | 2 | A | Trial end, grace period, renewal, cancel-at-period-end |
| P-07 | Upgrade / downgrade with proration | S | 3 | A | Downgrade blocked if usage exceeds new limits |
| P-08 | Entitlement enforcement + usage metering | M | 2 | A/API | Counters: users, technicians, branches, work orders/month, SMS, storage |
| P-09 | Soft vs hard limits + overage policy per feature | S | 2 | A | Warn at 80%, block at 100% (configurable) |
| P-10 | Platform-issued invoices to tenants + payment collection | M | 3 | A | Paymob / Fawry / Stripe |
| P-11 | Dunning & failed-payment retry | S | 3 | A | |
| P-12 | Platform team, roles, permissions (separate guard) | M | 1 | A | Not `tenant_id` scoped |
| P-13 | Tenant health & usage dashboard | S | 3 | A | Active users, jobs, sync backlog, last login |
| P-14 | Support impersonation ("login as") with audit + banner | S | 2 | A | Every impersonated session fully audited |
| P-15 | Global reference data — countries, currencies, timezones, UoM, tax catalogue | M | 1 | A | Seeded, not tenant-owned |
| P-16 | Exchange rate management (manual + provider import) | S | 3 | A | Rate type: spot / central bank / contract |
| P-17 | Announcements / release notes to tenants | C | 4 | A/W | |
| P-18 | Tenant data export & offboarding package | S | 3 | A | PDPL 151/2020 requirement |
| P-19 | Data region / residency setting per tenant | C | 4 | A | Egypt default |
| P-20 | System health — queue, failed jobs, scheduler, DB, disk | M | 1 | A | Filament widget + alerting |

---

# T · Tenancy & Organization — الشركة والفروع والصلاحيات

*Who: company owner / general manager.*

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| T-01 | Company profile — legal name, tax registration, logo, contacts | M | 1 | A | |
| T-02 | Tenant settings — currency, functional currency, timezone, locale, fiscal year, tax-inclusive pricing, booking mode | M | 1 | A | Drives every calculation in the system |
| T-03 | Branches — CRUD, main branch, phone/address, geo, working hours, active flag | M | 1 | A | |
| T-04 | User invitations & membership acceptance | M | 1 | A | Invite by email or phone, expiring link |
| T-05 | Membership management — status, membership number, joined date, deactivate | M | 1 | A | Deactivate ≠ delete (history preserved) |
| T-06 | Branch access per member — allowed branches + default branch | M | 1 | A | Any branch-scoped call re-checks this |
| T-07 | Roles — system + custom, code, description, active flag | M | 1 | A | |
| T-08 | Permission catalogue per module (view/create/update/delete/approve/export/assign) | M | 1 | A | Global, seeded, never deleted if used |
| T-09 | Role → permission assignment | M | 1 | A | |
| T-10 | Role assignment to member with scope (tenant-wide or specific branch) | M | 1 | A | Multiple roles per member |
| T-11 | Time-bound assignments (start / expiry) | S | 2 | A | Delegation for leave coverage |
| T-12 | Role revocation with reason (never hard delete) | M | 1 | A | |
| T-13 | Role hierarchy level — nobody grants above their own level | M | 1 | A | Enforced server-side, not UI-only |
| T-14 | Protected roles — owner / general manager cannot be edited by peers | M | 1 | A | Maker-checker on sensitive changes |
| T-15 | Document numbering configuration — prefix, padding, per-branch or per-tenant, yearly reset | M | 1 | A | Gapless invoice numbering is a legal requirement |
| T-16 | Tenant & branch documents (CR, tax card, contracts) | S | 2 | A | medialibrary collections |
| T-17 | Audit log viewer — filter by actor, action, subject, date; export | M | 1 | A | Read-only, append-only |
| T-18 | Tenant audit of permission changes specifically | M | 1 | A | Separate report: who granted what, when |

---

# E · Employees, Skills & Technicians — الموظفون والفنيون

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| E-01 | Employee record without login account | M | 1 | A | Many field staff never log in |
| E-02 | Employee code auto-generation + job title, employment type, hire/termination date | M | 1 | A | |
| E-03 | Link employee ↔ system membership (same tenant only) | M | 1 | A | Optional; one-to-one |
| E-04 | Manager hierarchy (self-referencing, no cycles) | S | 2 | A | |
| E-05 | Branch assignments — multiple branches, one primary, effective dates, history | M | 1 | A | Primary flag must be unique per employee |
| E-06 | Skills catalogue — code, name, category, requires certification | M | 2 | A | |
| E-07 | Specialties catalogue (broader domain than skill) | M | 2 | A | e.g. "AC Maintenance" vs "Refrigerant Charging" |
| E-08 | Employee skills — proficiency level, months of experience, verified by/at, valid until | M | 2 | A | |
| E-09 | Expiry alerts for skills & certifications | S | 3 | A | Notify manager 30/7 days before |
| E-10 | Employee specialties — proficiency + primary flag | M | 2 | A | |
| E-11 | Certifications — name, authority, number, issue/expiry, attachment | M | 2 | A | |
| E-12 | Certification verification workflow — pending / verified / rejected / expired | M | 2 | A | Only verified counts as qualification |
| E-13 | Technician profile — code, availability status, max open jobs, service radius | M | 1 | A | Technician must be an employee |
| E-14 | Technician availability board — on shift / on job / available / offline / leave | M | 2 | A | |
| E-15 | Employee 360 profile — jobs, attendance, skills, certs, utilization, rating | S | 2 | A | Single screen, tabs |
| E-16 | Utilization & productivity report per technician | S | 3 | A | Jobs/day, avg duration, first-time-fix |
| E-17 | Technician mobile onboarding — device registration, offline data bundle, permissions | M | 2 | T | |
| E-18 | Staff self-service (my profile, my schedule, my jobs, my attendance) | S | 2 | W | Mobile-first web |

---

# S · Shifts, Holidays & Attendance — الورديات والحضور

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| S-01 | Shift templates — start/end, cross-midnight, planned break, branch or tenant-wide | M | 3 | A | |
| S-02 | Weekly work schedule templates — per day, multiple shifts per day | M | 3 | A | |
| S-03 | Assign schedule to employee over a date range (overlap prevention) | M | 3 | A | |
| S-04 | Generate shift assignments from schedule (idempotent) + manual override | M | 3 | A | Re-running must not duplicate |
| S-05 | My schedule view for employees | M | 3 | W | |
| S-06 | Holiday calendar — tenant-wide, per branch, recurring annual, country seed | M | 3 | A | Required before absence can be computed |
| S-07 | Leave types — paid/unpaid, approval required, annual entitlement, carry-forward | M | 3 | A | |
| S-08 | Leave requests — employee requests, manager approves/rejects, balance updates | M | 3 | W | |
| S-09 | Leave balances per employee/type/year | S | 3 | A | |
| S-10 | Attendance policies — grace period, early check-in window, late threshold, offline allowed, max offline age, location required + accuracy, clock-drift threshold, self-approval allowed | M | 3 | A | Missing policy fields = wrong payroll-grade data |
| S-11 | Policy assignment — tenant default / branch / employee, with priority resolution | M | 3 | A | Employee > Branch > Tenant |
| S-12 | Check-in / check-out / break start / break end (online) | M | 3 | T/W | |
| S-13 | Optional GPS + accuracy capture, only when policy requires it | S | 3 | T | Never mandatory by default |
| S-14 | Offline attendance capture — local queue, device time + timezone + offset stored | M | 4 | T | |
| S-15 | Attendance records — per shift: status, worked/break/late/early-leave minutes, recalculation from accepted events | M | 3 | A | |
| S-16 | Attendance exceptions — 12 codes (duplicate, unknown shift, outside window, bad sequence, clock drift, overlapping shift, missing in/out, location, late sync, branch mismatch) | M | 3 | A | Review queue |
| S-17 | Exception resolution — resolve / waive / reject with note, kept forever | M | 3 | A | |
| S-18 | Attendance adjustments — request → approve → creates MANUAL event | M | 4 | A/W | Original event is never edited |
| S-19 | Self-approval guard | M | 4 | A | Policy-controlled |
| S-20 | Attendance register — daily/monthly grid per branch, bulk review | M | 3 | A | |
| S-21 | Attendance export (Excel/CSV) | S | 3 | A | |
| S-22 | Lateness / absence / hours reports | S | 4 | A | Raw hours only — no overtime pay |
| S-23 | Device clock drift detection & server time normalisation | M | 4 | API | Server decides `normalized_occurred_at` |
| S-24 | Late-sync flagging — events arriving after the allowed window go to review | S | 4 | A | Never silently accepted |
| S-25 | Absence finalisation job — only after shift end + sync window + no pending operations | M | 4 | API | Prevents false absence |
| S-26 | Overtime **not** computed | — | — | — | Out of scope: record raw worked minutes only |
| S-27 | Payroll | — | — | — | **Out of scope** |

---

# C · CRM — العملاء

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| C-01 | Customer master — individual / company / establishment, code, tax registration, credit limit, payment terms | M | 1 | A | |
| C-02 | Customer contacts — multiple people per customer, primary flag, role | M | 2 | A | |
| C-03 | Customer addresses — label, city, district, geo, default billing / default service | M | 2 | A | |
| C-04 | Customer sites — building, floor, apartment, access instructions, on-site contact, geo | M | 2 | A | The unit a technician actually visits |
| C-05 | Customer documents (contracts, national ID, tax card) | S | 2 | A | |
| C-06 | Notes & interaction timeline — call, visit, WhatsApp, email; next action date | M | 2 | A | |
| C-07 | Customer agreements / service contracts — coverage, SLA, pricing, billing cycle, start/end, renewal | S | 3 | A | Drives recurring work orders |
| C-08 | Customer 360 — bookings, work orders, invoices, balance, assets, tickets, interactions | M | 1 | A | |
| C-09 | Duplicate detection (phone, tax number) + merge | S | 2 | A | Merge keeps audit trail |
| C-10 | Tags on customers/assets/jobs (spatie/laravel-tags) | S | 2 | A | Segmentation and quick filters |
| C-11 | Customer balance & statement view | M | 3 | A | |
| C-12 | Customer portal identity — invite, verify, portal roles | S | 4 | P | See module X |

---

# A · Assets & Equipment — الأصول والمعدات

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| A-01 | Asset categories (tree) with category-specific attribute schema | M | 2 | A | e.g. AC → tonnage, gas type |
| A-02 | Manufacturers & models catalogue | M | 2 | A | Model can carry default parts / specs |
| A-03 | Assets — serial, model, purchase date/cost, install date, expected life, location/site, status | M | 2 | A | |
| A-04 | Asset ownership & custody (customer-owned / rented / under contract) | S | 2 | A | |
| A-05 | Warranty — provider, type, start/end, coverage terms, claim status | M | 2 | A | Shown automatically on new work order |
| A-06 | Warranty expiry alerts + auto "in warranty" badge on jobs | M | 2 | A | |
| A-07 | QR / barcode labels + scan-to-lookup (asset, site, work order) | S | 3 | T | Big time-saver in the field |
| A-08 | Inspections — template-based, results, next-due date | S | 3 | A/T | |
| A-09 | Maintenance plans — interval by date / usage, generate due work orders | S | 3 | A | |
| A-10 | Fault log — reported faults per asset with resolution link | S | 3 | A | |
| A-11 | Asset history 360 — maintenance, faults, parts used, inspections, documents, warranty | M | 2 | A | |
| A-12 | Asset documents (manuals, certificates, photos) | S | 2 | A | |
| A-13 | Lifecycle events — install, relocate, retire, dispose | C | 4 | A | |
| A-14 | Fixed-asset depreciation | — | — | — | **Out of scope** |

---

# B · Services & Bookings — الخدمات والحجوزات

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| B-01 | Service categories (tree) | M | 1 | A | |
| B-02 | Services — code, duration, base price, tax class, required skills, checklist template, warranty period | M | 1 | A | |
| B-03 | Service packages / bundles — service + parts, package price | S | 2 | A | |
| B-04 | Price lists — per branch, currency, customer segment | S | 2 | A | |
| B-05 | Contract prices per customer | S | 3 | A | Overrides list price |
| B-06 | Service areas — cities/districts/zones, coverage per branch, travel fee | M | 2 | A | |
| B-07 | Availability rules — working hours, capacity per slot, lead time, cutoff, blackout dates | M | 2 | A | |
| B-08 | Booking request intake — staff-created | M | 1 | A | |
| B-09 | Booking intake — customer self-service | S | 3 | P | |
| B-10 | Booking intake — WhatsApp | C | 5 | API | Phase-later integration |
| B-11 | Booking mode — approval / direct / both, per tenant and per service | M | 1 | A | Already in tenant settings |
| B-12 | Approval queue — accept / propose alternative / reject with reason | M | 1 | A | |
| B-13 | Slot selection with capacity check and double-booking prevention | M | 2 | A/W | DB-level guarantee, not UI-only |
| B-14 | Reschedule & cancel with policy (cutoff window, fees) | S | 2 | A | |
| B-15 | Booking status history + customer notifications | M | 2 | A | |
| B-16 | Convert booking → work order (auto or manual) | M | 1 | A | |
| B-17 | Calendar views — day / week / month by branch or technician | M | 2 | A | |
| B-18 | Public branded booking page per tenant | C | 3 | W | Subdomain or path |
| B-19 | Recurring bookings from agreements | S | 3 | A | |

---

# W · Work Orders & Field Operations — أوامر العمل والزيارات

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| W-01 | Work order — number, source (booking / manual / contract / recurring), priority, SLA due, customer/site/asset, description | M | 1 | A | |
| W-02 | Work order items — services, parts, custom lines; qty, unit price, tax, discount | M | 1 | A | |
| W-03 | Status machine + full history (who, when, from → to, note) | M | 1 | A | Transitions restricted by role |
| W-04 | Dispatch board — list + map, assign/reassign technician, route hint | M | 2 | A | |
| W-05 | Technician assignment with accept / decline | M | 2 | A/T | |
| W-06 | Visits — multiple per work order, scheduled window, actual start/end, travel time, status | M | 2 | A/T | |
| W-07 | Checklists — template per service, item types (check / text / number / photo / signature), required flags | M | 2 | T | |
| W-08 | Work log — time entries, start/stop, notes | M | 2 | T | Source of labour costing |
| W-09 | Diagnosis record — findings, cause, recommended action | M | 1 | A | |
| W-10 | Repair actions performed — catalogue + free text | S | 2 | A | |
| W-11 | Parts consumption — from warehouse or technician van stock, qty, serial/batch | M | 2 | A/T | Posts a stock movement |
| W-12 | Parts request from the field + approval | S | 2 | T | |
| W-13 | On-site quote & customer approval (approve / reject, with evidence) | M | 2 | T | |
| W-14 | Signatures — customer + technician, stored as media with hash | M | 2 | T | |
| W-15 | Photos before / after / evidence, required-collection rules | M | 2 | T | medialibrary |
| W-16 | Service report PDF — findings, actions, parts, photos, signature, recommendations | M | 2 | A | Arabic RTL + QR |
| W-17 | Completion record — checklist done, next-visit recommendation, warranty note | M | 2 | A/T | |
| W-18 | Customer rating & feedback on completed job | S | 3 | P | |
| W-19 | Supervisor quality review / rework flag | S | 3 | A | |
| W-20 | Work order timeline — statuses, comments, internal notes, mentions | M | 2 | A | |
| W-21 | Recurring / scheduled maintenance generation | S | 3 | A | From agreements and maintenance plans |
| W-22 | SLA tracking — response & resolution targets, breach alerts | S | 3 | A | |
| W-23 | Technician PWA — my day, job detail, offline cache, checklist, photos, signature, parts, sync | M | 2 | T | Core differentiator |
| W-24 | Offline work execution + sync + conflict review UI | M | 3 | T | See module O |
| W-25 | Mass actions — bulk assign, bulk status, bulk export | S | 3 | A | |

---

# I · Inventory & Warehouses — المخازن والمخزون

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| I-01 | Warehouses per branch + mobile/van warehouse per technician | M | 2 | A | Van stock is a real warehouse |
| I-02 | Warehouse locations / bins (optional depth) | C | 3 | A | |
| I-03 | Product categories (tree) | M | 2 | A | |
| I-04 | Units of measure + conversions | M | 2 | A | |
| I-05 | Products — code, barcode, tax class, min/max, serial-tracked, batch-tracked, cost method | M | 2 | A | |
| I-06 | Product variants (size, capacity, colour) | S | 3 | A | |
| I-07 | Suppliers price list per product | S | 3 | A | |
| I-08 | Stock balances — on hand, reserved, available, weighted average cost | M | 2 | A | |
| I-09 | Stock movement ledger — immutable, every movement typed and sourced | M | 2 | A | Never delete a movement |
| I-10 | Stock transfers — request → approve → ship → receive; in-transit state | S | 3 | A | |
| I-11 | Stock reservations for work orders and bookings | S | 3 | A | |
| I-12 | Stock counts — cycle / full, variance, approval, posting | S | 3 | A | |
| I-13 | Stock adjustments with reason codes + approval | M | 3 | A | |
| I-14 | Work order material consumption — issue, return unused | M | 2 | A/T | |
| I-15 | Valuation (weighted average) + COGS posting to accounting | S | 4 | A | |
| I-16 | Low-stock alerts + reorder suggestions | S | 3 | A | |
| I-17 | Serial / batch tracking with warranty linkage | S | 3 | A | |
| I-18 | Van stock reconciliation & custodian handover | S | 3 | A | |
| I-19 | Inventory reports — stock card, movement, aging, valuation, variance | S | 3 | A | |
| I-20 | Negative stock control (allow / block per tenant) | M | 2 | A | Policy setting |

---

# U · Procurement — المشتريات

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| U-01 | Suppliers — contacts, payment terms, tax data, rating | S | 3 | A | |
| U-02 | Purchase requests with approval workflow | S | 3 | A | |
| U-03 | Supplier quotations + comparison | C | 4 | A | |
| U-04 | Purchase orders — approve, send, partial receive, cancel | M | 3 | A | |
| U-05 | Goods receipt with QC and quantity/price variance | M | 3 | A | Creates stock movements |
| U-06 | Supplier invoices | S | 4 | A | |
| U-07 | Three-way match — PO / GRN / invoice, tolerance rules | S | 4 | A | |
| U-08 | Supplier returns / debit notes | S | 4 | A | |
| U-09 | Supplier payments with allocations and advances | S | 4 | A | |
| U-10 | Landed cost allocation (freight, customs) | C | 4 | A | |
| U-11 | Supplier aging + statement | S | 4 | A | |

---

# F · Financial — AR, Billing & Tax — الفواتير والتحصيل

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| F-01 | Customer invoice from work order / contract / manual | M | 1 | A | Gapless numbering per tenant policy |
| F-02 | Invoice line tax handling — inclusive and exclusive display | M | 2 | A | Egypt usually shows tax-inclusive |
| F-03 | Discounts — line level and invoice level, with reason | M | 2 | A | |
| F-04 | Credit notes and debit notes (reversal), linked to original | M | 3 | A | Posted documents are never edited |
| F-05 | Customer payments — cash, bank transfer, wallet, card; partial and advance | M | 1 | A | |
| F-06 | Payment allocation to invoices + unallocated credit handling | M | 2 | A | |
| F-07 | Refunds | S | 3 | A | |
| F-08 | Technician cash collection + handover + reconciliation | M | 2 | A/T | Cash in the field is a real control risk |
| F-09 | Tax rates & tax rules — by service/product/customer region | M | 2 | A | VAT 14% default for Egypt |
| F-10 | Withholding tax support (customer-side) | S | 4 | A | Common requirement for B2B |
| F-11 | ETA e-invoice submission — sign, submit, QR, status polling, retry | S | 4 | API | **Legal requirement** for registered Egyptian businesses |
| F-12 | ETA credit/debit note submission | S | 4 | API | |
| F-13 | Financial period lock per module | M | 4 | A | Blocks posting into closed periods |
| F-14 | Customer statement + AR aging (30/60/90) | M | 3 | A | |
| F-15 | Dunning / payment reminders | C | 4 | A | |
| F-16 | Expense capture — cash/bank, category, receipt, approval | S | 3 | A | |
| F-17 | Cash & bank accounts + reconciliation | C | 4 | A | |
| F-18 | Multi-currency transactions + FX gain/loss on settlement | S | 4 | A | Needs exchange-rate policy decided |
| F-19 | Receipt vouchers / proof of payment PDF | M | 2 | A | |

---

# G · General Accounting — المحاسبة العامة

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| G-01 | Chart of accounts — tree, account types, control accounts, active flag | M | 4 | A | Seeded Egyptian-friendly default chart |
| G-02 | Journal entries — manual and auto-generated | M | 4 | A | Auto entries from invoices, payments, stock |
| G-03 | Posting with balance validation (debits = credits) | M | 4 | API | Hard invariant, tested |
| G-04 | Reversal entries only — no editing posted entries | M | 4 | A | |
| G-05 | Auto-posting rules / account mapping per document type | M | 4 | A | Configurable, not hard-coded |
| G-06 | General ledger + account statement | M | 4 | A | |
| G-07 | Trial balance | M | 4 | A | |
| G-08 | Accounting dimensions on lines — branch, cost centre, project, asset | S | 4 | A | |
| G-09 | Fiscal years, accounting periods, period closing | M | 4 | A | |
| G-10 | Opening balances import | M | 4 | A | Needed to onboard a real company |
| G-11 | Profit & loss, balance sheet | S | 5 | A | |
| G-12 | Cash flow statement (indirect) | C | 5 | A | |
| G-13 | VAT return summary / tax report | S | 5 | A | |
| G-14 | Multi-currency revaluation entries | C | 5 | A | |
| G-15 | Recurring journals and accruals | C | 5 | A | |
| G-16 | Budgeting, consolidation across tenants | — | — | — | **Out of scope** |

---

# O · Offline & Sync — العمل بدون إنترنت

*Cross-cutting. Every offline-capable feature above depends on these.*

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| O-01 | Device registration, trust, revoke, last-seen, app/OS version | M | 2 | T/API | |
| O-02 | Sync batch + operation protocol with per-device sequence | M | 2 | API | Server processes a batch in order |
| O-03 | Idempotency — client-generated UUIDs for operations and entities | M | 2 | T/API | Retry must never duplicate |
| O-04 | Server re-validation of every offline operation (tenant, permission, branch, business rules) | M | 2 | API | Server is the source of truth |
| O-05 | Optimistic version check per record | M | 2 | API | Detects stale edits instead of overwriting |
| O-06 | Conflict taxonomy + resolution strategy (server-wins / field merge / manual review) | M | 3 | A | |
| O-07 | Conflict review screen with client and server snapshots | M | 3 | A | |
| O-08 | Server event feed + per-device cursors + delta pull | M | 3 | API | |
| O-09 | Offline media upload queue — resumable, compressed, retry/backoff | M | 2 | T | Photos are the heaviest payload |
| O-10 | Clock offset tracking and drift policy | M | 3 | T/API | |
| O-11 | Sync observability — backlog, per-device health, failure alerts | M | 3 | A | |
| O-12 | Device data minimisation + remote wipe on revocation | S | 3 | T | PII on lost phones |
| O-13 | Offline "readiness" bundle download before first visit | S | 2 | T | Site, asset, history, parts |

---

# N · Notifications & Integrations — الإشعارات والتكاملات

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| N-01 | Notification templates — email / SMS / WhatsApp / in-app / push, Arabic + English | M | 2 | A | Variables + preview |
| N-02 | Per-event channel routing and tenant preferences | S | 3 | A | |
| N-03 | In-app notification centre + unread badge | S | 2 | A/W/T | |
| N-04 | SMS provider integration (Egyptian aggregator) | M | 3 | API | Booking confirmations, OTP |
| N-05 | WhatsApp Cloud API — templates, opt-in, delivery status | S | 4 | API | |
| N-06 | Transactional email with queue, bounce and suppression handling | M | 2 | API | |
| N-07 | Outbound webhooks — signed, retried, delivery log, per-event subscriptions | S | 4 | API | |
| N-08 | API clients — keys, scopes, rate limits, IP allowlist, OpenAPI docs | S | 4 | API | |
| N-09 | Integration framework + logs (payment gateway, Google Calendar, maps) | S | 4 | API | |
| N-10 | Integration log viewer + replay | C | 4 | A | |
| N-11 | Payment gateway (online card/wallet) | S | 4 | P | Paymob / Fawry |

---

# R · Media, Reporting & Ops — الملفات والتقارير والتشغيل

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| R-01 | Media library — collections per entity, tenant isolation, signed URLs, conversions, size limits | M | 1 | A/T | medialibrary + Filament plugin |
| R-02 | Tags across customers, assets, jobs, products | S | 2 | A | spatie/laravel-tags + Filament plugin |
| R-03 | Document templates with tenant branding (invoice, receipt, WO report, statement) | M | 2 | A | |
| R-04 | PDF generation with Arabic RTL + QR | M | 2 | API | Font embedding matters |
| R-05 | Report catalogue — filters, saved views, column choice | S | 3 | A | |
| R-06 | Export jobs — Excel / CSV / PDF, queued, expiring download links | M | 2 | A | Large exports must not block |
| R-07 | Dashboards & KPI widgets — revenue, jobs, SLA, utilization, AR, stock | M | 2 | A | Role-aware |
| R-08 | Scheduled reports by email | C | 4 | A | |
| R-09 | Global search — customers, sites, assets, work orders, invoices, serial numbers | M | 2 | A/W | |
| R-10 | Custom fields per entity (tenant-defined) | C | 4 | A | |
| R-11 | Data import — customers, assets, products, opening balances, with mapping and validation report | S | 3 | A | Determines how fast a tenant can go live |
| R-12 | Audit trail per record (timeline tab) | M | 2 | A | |
| R-13 | Activity log on every status/cost/assignment change | M | 1 | A | Already in current app |

---

# X · Customer Portal — بوابة العميل

| ID | Feature | Pri | Ph | S | Notes |
|---|---|---|---|---|---|
| X-01 | Signup / login — phone OTP or email, forgot password | S | 4 | P | Phone-first for Egypt |
| X-02 | Submit booking request + choose slot | S | 3 | P | |
| X-03 | Track work order status and technician arrival window | S | 4 | P | No live GPS tracking by default |
| X-04 | Approve quotes, pay online, download invoices and receipts | S | 4 | P | |
| X-05 | My assets, service history, warranty status | S | 4 | P | |
| X-06 | My service agreements + renewal request | C | 5 | P | |
| X-07 | Support tickets / chat with attachments | C | 5 | P | |
| X-08 | Rate a completed visit | S | 3 | P | |
| X-09 | Notification preferences | C | 4 | P | |
| X-10 | Portal roles within a customer organisation (admin / viewer) | C | 5 | P | For B2B customers |

---

# Cross-cutting requirements (apply to every feature)

| Area | Requirement |
|---|---|
| **Tenant isolation** | Every query, job, export, report and sync operation is tenant-scoped and re-validated server-side. IDs in URLs are `public_id` only. |
| **Authorization** | Permission check **and** branch-scope check on every action. Hiding UI is never the control. |
| **Audit** | Who / when / from-where for every sensitive action; append-only; survives user deactivation. |
| **Time** | Stored UTC, displayed in tenant timezone; device time kept only as evidence. |
| **Money** | `DECIMAL(19,4)` in DB, decimal strings in PHP, explicit rounding policy, no floats anywhere. |
| **Immutable financial & stock documents** | Correction by reversal document, never by edit or delete. |
| **Arabic + English** | Full RTL support in admin, web, PDF and portal; Arabic PDF font embedding. |
| **Idempotency** | Every mobile-originated write has a client UUID and is safe to retry. |
| **Numbering** | All legal documents numbered through one sequence service; no gaps, no reuse. |
| **Backups** | Daily full + point-in-time recovery; restore drill tested quarterly. |
| **Observability** | Queue health, sync backlog, failed jobs, slow queries, error tracking, alerting. |
| **Compliance** | PDPL 151/2020 (data export, retention, processing), ETA e-invoicing, VAT 14%, e-signature validity. |
| **Security** | Sanctum device tokens, 2FA for admins, rate limiting, signed media URLs, encrypted backups, least-privilege DB user (no UPDATE/DELETE on audit tables). |
| **Performance targets** | List screens < 300 ms p95, dashboard < 1 s, sync batch of 100 operations < 5 s. |

---

# Explicitly **out of scope** for v1

- Payroll, salary, and employee self-service payslips
- Biometric / fingerprint devices
- Mandatory GPS tracking of technicians
- Overtime calculation and approvals
- Fixed-asset depreciation and budgeting
- Manufacturing / MRP / BOM production
- Consolidation across tenants or multi-company ledgers
- Marketplace, lead generation, or consumer app
- IoT telemetry and predictive maintenance
- AI-based dispatch routing (revisit after 1 year of real data)

---

# Summary

| Module | Features | Must | Phase 1 block |
|---|---|---|---|
| P · Platform & SaaS | 20 | 10 | P-01…P-04, P-12, P-15, P-20 |
| T · Tenancy & Organization | 18 | 16 | almost all |
| E · Employees & Technicians | 18 | 13 | E-01…E-03, E-05, E-13 |
| S · Shifts & Attendance | 25 | 20 | — (Phase 3/4) |
| C · CRM | 12 | 7 | C-01, C-08 |
| A · Assets & Equipment | 14 | 6 | Phase 2 |
| B · Services & Bookings | 19 | 11 | B-01, B-02, B-06…B-08, B-11…B-13, B-15…B-17 |
| W · Work Orders & Field Ops | 25 | 16 | W-01…W-03, W-09, W-23 |
| I · Inventory | 20 | 8 | simple subset (~4) |
| U · Procurement | 11 | 2 | Phase 3/4 |
| F · Financial | 19 | 10 | F-01, F-05, F-19 |
| G · General Accounting | 15 | 9 | Phase 4 |
| O · Offline & Sync | 13 | 11 | O-01…O-03 |
| N · Notifications | 11 | 3 | Phase 2/3 |
| R · Media & Reporting | 13 | 8 | R-01, R-13 |
| X · Customer Portal | 10 | 0 | Phase 3+ |
| **Total** | **263** | **150** | |

**Phase 1 realistic scope:** ~50 features — tenancy, roles, branches, employees, customers, services, bookings, work orders, visits, photos, simple parts, invoice + cash payment, PDF, audit, device sync for jobs. That is already a sellable product.
