# FieldOps — Phase 1 Database Schema

**Laravel 13 · MySQL 8.0.16+ · InnoDB · utf8mb4**

This file contains the **schema blocks only** — no full migration classes, no business-rule essays. Every table starts with the Artisan command that creates it.

> **Scope:** Phase 1 vertical slice — Tenancy · Staff · CRM · Catalog · Bookings · Work Orders · Parts · Financial · Offline Sync.
> Shifts/Attendance, Assets, Procurement, General Ledger, Portal → later files.

---

## Table of contents

1. [Conventions (read once)](#1-conventions-read-once)
2. [Reference tables](#2-reference-tables) — countries · currencies · timezones
3. [Platform & SaaS](#3-platform--saas) — plans · plan_prices · features · plan_features · platform roles
4. [Tenancy](#4-tenancy) — tenants · tenant_settings · tenant_subscriptions
5. [Identity & organization](#5-identity--organization) — users · memberships · branches · roles · permissions · assignments
6. [Operations foundation](#6-operations-foundation) — document_sequences · audit_logs
7. [Staff & technicians](#7-staff--technicians) — employees · branches · skills · specialties · certifications
8. [CRM](#8-crm) — customers · contacts · addresses · sites · interactions
9. [Catalog](#9-catalog) — service_categories · services · service_skills · tax_rates
10. [Bookings](#10-bookings) — bookings · booking_services · booking_status_history
11. [Work orders & visits](#11-work-orders--visits) — work_orders · items · history · assignments · visits · work_logs
12. [Parts (minimal inventory)](#12-parts-minimal-inventory) — warehouses · products · stock_balances · stock_movements · work_order_parts
13. [Financial](#13-financial) — invoices · invoice_items · payments · payment_allocations
14. [Offline sync](#14-offline-sync) — devices · batches · operations · conflicts · server_events · cursors
15. [Tables you must NOT create](#15-tables-you-must-not-create)
16. [Deferred to later phases](#16-deferred-to-later-phases)
17. [Migration run order](#17-migration-run-order)

---

## 1. Conventions (read once)

### 1.1 Types used everywhere

| Concept | Laravel | MySQL |
|---|---|---|
| PK | `$table->id()` | `BIGINT UNSIGNED AUTO_INCREMENT` |
| Public identifier | `$table->ulid('public_id')` | `CHAR(26)` |
| Money | `$table->decimal('x', 19, 4)` | `DECIMAL(19,4)` |
| Quantity | `$table->decimal('x', 20, 6)` | `DECIMAL(20,6)` |
| Percentage | `$table->decimal('x', 9, 6)` | `DECIMAL(9,6)` |
| Lat / Lng | `$table->decimal('x', 10, 7)` | `DECIMAL(10,7)` |
| Accuracy (m) | `$table->decimal('x', 10, 2)` | `DECIMAL(10,2)` |
| Timestamps | `$table->timestamps(6)` | `DATETIME(6)` |
| Soft delete | `$table->softDeletes('deleted_at', 6)` | `DATETIME(6)` |
| Enums / status | `$table->string('status', 30)` | `VARCHAR(30)` + app enum |

**Never** use `enum()` column type (altering it later requires a rebuild), and **never** use `float`/`double` for money.

### 1.2 Tenant isolation contract

Every tenant-owned table gets:

```php
$table->unsignedBigInteger('tenant_id');
```

`UNIQUE (tenant_id, id)` is added **only on tables that are referenced by another tenant-owned table** — that is what makes the composite FK possible. Leaf tables (items, history, pivots, balances) do not need it; adding it everywhere costs a redundant index on every insert.

The `tenant_id → tenants.id` FK **and** all parent FKs are composite `(tenant_id, parent_id)`. Laravel's `Blueprint` cannot express composite FKs, so use this helper once (put it in `database/migrations/helpers.php` and `require` it from the migration files; import `Illuminate\Support\Facades\DB` there):

```php
/**
 * @param  array<string, string|array<int,string>>  $refs
 *         ['customers' => 'customer_id', 'employees' => ['employee_id', 'verified_by_employee_id']]
 */
function tenant_fk(string $table, array $refs = []): void
{
    DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$table}_tenant_fk`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT");

    foreach ($refs as $refTable => $columns) {
        foreach ((array) $columns as $column) {
            DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$table}_{$column}_tenant_fk`
                FOREIGN KEY (`tenant_id`, `{$column}`) REFERENCES `{$refTable}`(`tenant_id`, `id`)
                ON DELETE RESTRICT ON UPDATE RESTRICT");
        }
    }
}
```

**Model notes for the tables below:** history/pivot tables (`booking_status_history`, `work_order_status_history`, `role_permissions`, `service_skills`, `payment_allocations`, `stock_balances`) have no `updated_at` → set `public $timestamps = false;` or `const UPDATED_AT = null;` on the model. Immutable tables (`audit_logs`, `stock_movements`, `sync_operations`) must also block updates at the application layer.

Every tenant-owned table block below ends with one line: `tenant_fk('table_name', ['parent' => 'parent_id', ...]);`

### 1.3 Partial uniqueness (soft delete, active flags, "only one primary")

MySQL has no partial unique index. Use a **stored generated column that is NULL when the row is not "active"** — NULLs never collide in a unique index:

```php
// soft-delete safe code uniqueness
$table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');
$table->unique(['tenant_id', 'code', 'active_flag']);

// only one active primary branch per employee
$table->unsignedTinyInteger('primary_active')->storedAs('IF(is_primary = 1 AND effective_until IS NULL, 1, NULL)');
$table->unique(['tenant_id', 'employee_id', 'primary_active']);
```

### 1.4 CHECK constraints

```php
DB::statement("ALTER TABLE membership_role_assignments ADD CONSTRAINT chk_mra_scope
    CHECK ((scope_type = 'TENANT' AND branch_id IS NULL)
        OR (scope_type = 'BRANCH' AND branch_id IS NOT NULL))");
```

### 1.5 Two rules that save you later

- **`public_id` is generated on the client for offline-created entities** (ULID). The server accepts it if it is a valid ULID and unused inside the tenant; otherwise it returns a conflict.
- **Attachments are never columns.** Photos, signatures, documents → `spatie/laravel-medialibrary` (`media` table + `tenant_id` column + per-tenant path prefix). See §15.

---

## 2. Reference tables

Global, not tenant-owned. Seed them, never edit by hand in production.

### 2.1 `countries`

```bash
php artisan make:model Country -m
```

```php
Schema::create('countries', function (Blueprint $table) {
    $table->id();
    $table->char('iso2', 2)->unique();
    $table->char('iso3', 3)->unique();
    $table->string('name', 150);
    $table->string('phone_code', 10)->nullable();
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
});
```

### 2.2 `currencies`

```bash
php artisan make:model Currency -m
```

```php
Schema::create('currencies', function (Blueprint $table) {
    $table->id();
    $table->char('code', 3)->unique();          // EGP, USD, SAR
    $table->string('name', 100);
    $table->string('symbol', 10)->nullable();
    $table->unsignedTinyInteger('decimal_places')->default(2);
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
});
```

### 2.3 `timezones`

```bash
php artisan make:model Timezone -m
```

```php
Schema::create('timezones', function (Blueprint $table) {
    $table->id();
    $table->string('name', 100)->unique();      // Africa/Cairo
    $table->string('label', 150);
    $table->boolean('is_active')->default(true);
});
```

> `tenant_settings.timezone` stores the IANA name and has an FK to `timezones.name`.

---

## 3. Platform & SaaS

Platform-owned (no `tenant_id`).

### 3.1 `plans`

```bash
php artisan make:model Plan -mfs
```

```php
Schema::create('plans', function (Blueprint $table) {
    $table->id();
    $table->ulid('public_id')->unique();
    $table->string('code', 50)->unique();
    $table->string('name', 150);
    $table->text('description')->nullable();
    $table->string('status', 20)->default('active');   // active | hidden | retired
    $table->unsignedSmallInteger('trial_days')->default(14);
    $table->unsignedSmallInteger('sort_order')->default(0);
    $table->boolean('is_public')->default(true);
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);
});
```

### 3.2 `plan_prices`

```bash
php artisan make:model PlanPrice -mfs
```

```php
Schema::create('plan_prices', function (Blueprint $table) {
    $table->id();
    $table->foreignId('plan_id')->constrained()->restrictOnDelete();
    $table->foreignId('currency_id')->constrained()->restrictOnDelete();
    $table->string('billing_interval', 20);            // monthly | quarterly | yearly
    $table->string('market_code', 10)->default('EG');  // replaces a nullable FK — keeps UNIQUE simple
    $table->string('interval_label', 30)->nullable();  // "شهري", "سنوي"
    $table->decimal('amount', 19, 4);
    $table->date('effective_from');
    $table->date('effective_to')->nullable();
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);

    $table->unique(['plan_id', 'currency_id', 'billing_interval', 'market_code', 'effective_from'],
        'plan_prices_unique_offer');
});
```

> A subscription stores `plan_price_id` + `unit_amount`, so a later price change never rewrites contracted history.

### 3.3 `features`

```bash
php artisan make:model Feature -m
```

```php
Schema::create('features', function (Blueprint $table) {
    $table->id();
    $table->string('code', 100)->unique();      // technicians.max, work_orders.monthly, whatsapp
    $table->string('module', 80);               // staff | jobs | billing | integrations
    $table->string('name', 150);
    $table->string('value_type', 20);           // boolean | limit | enum
    $table->string('unit', 30)->nullable();     // count | sms | mb | month
    $table->string('description', 255)->nullable();
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
});
```

### 3.4 `plan_features`

```bash
php artisan make:model PlanFeature -mfs
```

```php
Schema::create('plan_features', function (Blueprint $table) {
    $table->id();
    $table->foreignId('plan_id')->constrained()->restrictOnDelete();
    $table->foreignId('feature_id')->constrained()->restrictOnDelete();
    $table->boolean('is_enabled')->default(true);
    $table->integer('limit_value')->nullable();       // NULL = unlimited
    $table->string('value_text', 100)->nullable();     // enum value
    $table->string('reset_period', 20)->nullable();    // never | monthly | yearly
    $table->string('overage_policy', 20)->default('block'); // block | allow | charge
    $table->timestamps(6);

    $table->unique(['plan_id', 'feature_id']);
});
```

### 3.5 Platform team

```bash
php artisan make:model PlatformRole -mfs
php artisan make:model PlatformPermission -m
php artisan make:model PlatformRolePermission -m
php artisan make:model PlatformUserRole -mfs
```

```php
Schema::create('platform_roles', function (Blueprint $table) {
    $table->id();
    $table->string('code', 100)->unique();
    $table->string('name', 150);
    $table->text('description')->nullable();
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
});

Schema::create('platform_permissions', function (Blueprint $table) {
    $table->id();
    $table->string('code', 150)->unique();       // tenants.suspend, plans.manage
    $table->string('module', 80);
    $table->string('name', 150);
    $table->string('description', 255)->nullable();
    $table->timestamps(6);
});

Schema::create('platform_role_permissions', function (Blueprint $table) {
    $table->id();
    $table->foreignId('role_id')->constrained('platform_roles')->restrictOnDelete();
    $table->foreignId('permission_id')->constrained('platform_permissions')->restrictOnDelete();
    $table->timestamp('created_at', 6)->nullable();

    $table->unique(['role_id', 'permission_id']);
});

Schema::create('platform_user_roles', function (Blueprint $table) {
    $table->id();
    $table->foreignId('user_id')->constrained()->restrictOnDelete();
    $table->foreignId('role_id')->constrained('platform_roles')->restrictOnDelete();
    $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
    $table->timestamp('created_at', 6)->nullable();

    $table->unique(['user_id', 'role_id']);
});
```

---

## 4. Tenancy

### 4.1 `tenants`

```bash
php artisan make:model Tenant -mfs
```

```php
Schema::create('tenants', function (Blueprint $table) {
    $table->id();
    $table->ulid('public_id')->unique();
    $table->string('code', 50)->unique();
    $table->string('name', 200);
    $table->string('legal_name', 200)->nullable();
    $table->string('tax_registration_number', 100)->nullable();
    $table->foreignId('country_id')->constrained()->restrictOnDelete();
    $table->string('status', 30)->default('trial');   // trial | active | suspended | cancelled | archived
    $table->string('data_region', 30)->default('eg');
    $table->string('billing_email', 190)->nullable();
    $table->timestamp('trial_ends_at', 6)->nullable();
    $table->timestamp('activated_at', 6)->nullable();
    $table->timestamp('suspended_at', 6)->nullable();
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->index(['status', 'deleted_at']);
});
```

### 4.2 `tenant_settings`

```bash
php artisan make:model TenantSetting -mfs
```

```php
Schema::create('tenant_settings', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->foreignId('default_currency_id')->constrained('currencies')->restrictOnDelete();
    $table->foreignId('functional_currency_id')->constrained('currencies')->restrictOnDelete();
    $table->string('timezone', 64)->default('Africa/Cairo');
    $table->string('locale', 10)->default('ar');
    $table->string('date_format', 30)->nullable();
    $table->string('booking_mode', 20)->default('approval');   // approval | direct | both
    $table->unsignedTinyInteger('financial_year_start_month')->default(1);
    $table->boolean('allow_multi_currency')->default(false);
    $table->boolean('tax_inclusive_pricing')->default(true);
    $table->unsignedTinyInteger('week_start_day')->default(6);  // 1=Mon … 7=Sun (Egypt = Saturday)
    $table->string('numbering_scope', 20)->default('tenant');   // tenant | branch
    $table->unsignedSmallInteger('booking_cutoff_hours')->default(2);
    $table->timestamps(6);

    $table->unique('tenant_id');
    $table->foreign('timezone')->references('name')->on('timezones')->restrictOnDelete()->restrictOnUpdate();
});

tenant_fk('tenant_settings');
```

### 4.3 `tenant_subscriptions`

```bash
php artisan make:model TenantSubscription -mfs
```

```php
Schema::create('tenant_subscriptions', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->foreignId('plan_id')->constrained()->restrictOnDelete();
    $table->foreignId('plan_price_id')->nullable()->constrained('plan_prices')->restrictOnDelete();
    $table->string('status', 30)->default('trialing');  // trialing | active | past_due | grace | suspended | cancelled
    $table->unsignedSmallInteger('quantity')->default(1);
    $table->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
    $table->decimal('unit_amount', 19, 4);              // contracted price snapshot
    $table->string('billing_interval', 20);
    $table->timestamp('current_period_start', 6);
    $table->timestamp('current_period_end', 6);
    $table->timestamp('trial_ends_at', 6)->nullable();
    $table->timestamp('grace_ends_at', 6)->nullable();
    $table->boolean('cancel_at_period_end')->default(false);
    $table->timestamp('canceled_at', 6)->nullable();
    $table->timestamp('ended_at', 6)->nullable();
    $table->timestamps(6);

    $table->unique(['tenant_id', 'id']);
    $table->index(['tenant_id', 'status']);
});

tenant_fk('tenant_subscriptions', ['plans' => 'plan_id']);
```

---

## 5. Identity & organization

### 5.1 `users` — additions to the starter-kit table

```bash
# الجدول موجود من الـ starter kit — لا تعيد إنشاءه
php artisan make:migration add_fieldops_columns_to_users_table
```

```php
Schema::table('users', function (Blueprint $table) {
    $table->ulid('public_id')->nullable()->after('id');
    $table->string('phone', 30)->nullable()->after('email');            // as typed
    $table->string('phone_normalized', 20)->nullable()->after('phone'); // E.164: +2010…
    $table->timestamp('phone_verified_at', 6)->nullable();
    $table->string('status', 30)->default('active');                    // active | suspended | disabled
    $table->timestamp('last_login_at', 6)->nullable();
    $table->string('locale', 10)->default('ar');
});

// after backfilling existing rows
DB::statement('ALTER TABLE users MODIFY public_id CHAR(26) NOT NULL');
DB::statement('ALTER TABLE users ADD UNIQUE users_public_id_unique (public_id)');
DB::statement('ALTER TABLE users ADD UNIQUE users_phone_normalized_unique (phone_normalized)');
```

> `email` stays globally unique (one global identity can belong to many tenants via memberships). `phone_normalized` is the login key for Egypt.

### 5.2 `tenant_memberships`

```bash
php artisan make:model TenantMembership -mfs
```

```php
Schema::create('tenant_memberships', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->foreignId('user_id')->constrained()->restrictOnDelete();
    $table->string('membership_number', 50)->nullable();
    $table->string('status', 30)->default('invited');   // invited | active | suspended | left
    $table->timestamp('invited_at', 6)->nullable();
    $table->timestamp('joined_at', 6)->nullable();
    $table->foreignId('invited_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'user_id']);
    $table->unique(['tenant_id', 'membership_number']);
    $table->index(['tenant_id', 'status']);
});

tenant_fk('tenant_memberships');
```

### 5.3 `branches`

```bash
php artisan make:model Branch -mfs
```

```php
Schema::create('branches', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('code', 50);
    $table->string('name', 150);
    $table->string('phone', 30)->nullable();
    $table->string('email', 190)->nullable();
    $table->foreignId('country_id')->constrained()->restrictOnDelete();
    $table->string('city', 100)->nullable();
    $table->text('address')->nullable();
    $table->decimal('latitude', 10, 7)->nullable();
    $table->decimal('longitude', 10, 7)->nullable();
    $table->boolean('is_main')->default(false);
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'code']);
    $table->index(['tenant_id', 'is_active']);
});

tenant_fk('branches');
```

### 5.4 `membership_branches`

```bash
php artisan make:model MembershipBranch -mfs
```

```php
Schema::create('membership_branches', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('tenant_membership_id');
    $table->unsignedBigInteger('branch_id');
    $table->boolean('is_default')->default(false);
    $table->timestamp('created_at', 6)->nullable();

    $table->unique(['tenant_id', 'tenant_membership_id', 'branch_id']);
    $table->index(['tenant_id', 'branch_id']);
});

tenant_fk('membership_branches', [
    'tenant_memberships' => 'tenant_membership_id',
    'branches' => 'branch_id',
]);
```

### 5.5 `permissions` (global catalogue)

```bash
php artisan make:model Permission -m
```

```php
Schema::create('permissions', function (Blueprint $table) {
    $table->id();
    $table->string('code', 150)->unique();      // work_orders.assign
    $table->string('module', 80);
    $table->string('name', 150);
    $table->string('description', 255)->nullable();
    $table->boolean('is_sensitive')->default(false);  // needs maker-checker
    $table->unsignedSmallInteger('sort_order')->default(0);
    $table->timestamps(6);
});
```

### 5.6 `roles`

```bash
php artisan make:model Role -mfs
```

```php
Schema::create('roles', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('code', 100);
    $table->string('name', 150);
    $table->text('description')->nullable();
    $table->boolean('is_system')->default(false);
    $table->boolean('is_active')->default(true);
    $table->unsignedTinyInteger('hierarchy_level')->default(50);  // lower = more powerful
    $table->unsignedBigInteger('created_by_membership_id')->nullable();
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'code', 'active_flag']);
    $table->index(['tenant_id', 'is_active']);
});

tenant_fk('roles', ['tenant_memberships' => 'created_by_membership_id']);
```

### 5.7 `role_permissions`

```bash
php artisan make:model RolePermission -m
```

```php
Schema::create('role_permissions', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('role_id');
    $table->foreignId('permission_id')->constrained()->restrictOnDelete();
    $table->timestamp('created_at', 6)->nullable();

    $table->unique(['tenant_id', 'role_id', 'permission_id']);
    $table->index(['tenant_id', 'permission_id']);
});

tenant_fk('role_permissions', ['roles' => 'role_id']);
```

### 5.8 `membership_role_assignments`

```bash
php artisan make:model MembershipRoleAssignment -mfs
```

```php
Schema::create('membership_role_assignments', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('tenant_membership_id');
    $table->unsignedBigInteger('role_id');
    $table->string('scope_type', 20);                                 // TENANT | BRANCH
    $table->unsignedBigInteger('branch_id')->nullable();
    $table->unsignedBigInteger('scope_branch_id')->storedAs('IFNULL(branch_id, 0)');
    $table->unsignedBigInteger('assigned_by_membership_id')->nullable();
    $table->timestamp('starts_at', 6)->nullable();
    $table->timestamp('expires_at', 6)->nullable();
    $table->timestamp('revoked_at', 6)->nullable();
    $table->timestamp('created_at', 6);
    $table->timestamp('updated_at', 6)->nullable();

    $table->unsignedTinyInteger('active_flag')->storedAs('IF(revoked_at IS NULL, 1, NULL)');

    // one ACTIVE assignment per membership + role + scope (revoked rows never block re-assignment)
    $table->unique(
        ['tenant_id', 'tenant_membership_id', 'role_id', 'scope_type', 'scope_branch_id', 'active_flag'],
        'mra_active_unique'
    );
    $table->index(['tenant_id', 'tenant_membership_id']);
    $table->index(['tenant_id', 'branch_id']);
    $table->index(['tenant_id', 'revoked_at', 'expires_at']);
});

tenant_fk('membership_role_assignments', [
    'tenant_memberships' => 'tenant_membership_id',
    'roles' => 'role_id',
    'branches' => 'branch_id',
]);

DB::statement("ALTER TABLE membership_role_assignments ADD CONSTRAINT chk_mra_scope
    CHECK ((scope_type = 'TENANT' AND branch_id IS NULL)
        OR (scope_type = 'BRANCH' AND branch_id IS NOT NULL))");
DB::statement('ALTER TABLE membership_role_assignments ADD CONSTRAINT chk_mra_dates
    CHECK (expires_at IS NULL OR starts_at IS NULL OR expires_at > starts_at)');
```

> `assigned_by_membership_id` has no composite FK on purpose: a revoking user may later leave the tenant, and the audit row must survive.

---

## 6. Operations foundation

### 6.1 `document_sequences`

```bash
php artisan make:model DocumentSequence -mfs
```

```php
Schema::create('document_sequences', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('branch_id')->nullable();
    $table->unsignedBigInteger('scope_branch_id')->storedAs('IFNULL(branch_id, 0)');
    $table->string('doc_type', 40);                  // invoice | work_order | booking | visit | payment
    $table->string('period_key', 10);                // 2026 | 2026-11
    $table->string('prefix', 20)->nullable();        // INV
    $table->unsignedTinyInteger('padding')->default(5);
    $table->unsignedBigInteger('last_number')->default(0);
    $table->timestamps(6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'doc_type', 'period_key', 'scope_branch_id']);
});

tenant_fk('document_sequences', ['branches' => 'branch_id']);
```

Allocation (gapless, row-locked, one statement):

```php
DB::statement('UPDATE document_sequences SET last_number = LAST_INSERT_ID(last_number + 1)
    WHERE tenant_id = ? AND doc_type = ? AND period_key = ? AND scope_branch_id = ?');
$next = DB::selectOne('SELECT LAST_INSERT_ID() AS n')->n;
```

### 6.2 `audit_logs` — append-only

```bash
php artisan make:model AuditLog -m
```

```php
Schema::create('audit_logs', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id')->nullable();   // NULL = platform action
    $table->string('actor_type', 20)->default('user');     // user | customer | system | platform
    $table->unsignedBigInteger('actor_user_id')->nullable();
    $table->unsignedBigInteger('actor_membership_id')->nullable();
    $table->string('action', 80);                          // work_order.assign
    $table->string('subject_type', 80);
    $table->unsignedBigInteger('subject_id')->nullable();
    $table->char('subject_public_id', 26)->nullable();
    $table->json('old_values')->nullable();
    $table->json('new_values')->nullable();
    $table->string('ip_address', 45)->nullable();
    $table->string('user_agent', 255)->nullable();
    $table->unsignedBigInteger('device_id')->nullable();
    $table->char('request_id', 26)->nullable();
    $table->timestamp('occurred_at', 6);

    $table->index(['tenant_id', 'occurred_at']);
    $table->index(['tenant_id', 'subject_type', 'subject_id']);
    $table->index(['tenant_id', 'actor_membership_id', 'occurred_at']);
    $table->index(['action', 'occurred_at']);
});
```

> No FKs on purpose (rows must outlive users/devices). Grant the app DB user `INSERT` only: `REVOKE UPDATE, DELETE ON audit_logs FROM 'fieldops'@'%';`

---

## 7. Staff & technicians

### 7.1 `employees`

```bash
php artisan make:model Employee -mfs
```

```php
Schema::create('employees', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('tenant_membership_id')->nullable();
    $table->string('employee_code', 40);
    $table->string('first_name', 100);
    $table->string('last_name', 100);
    $table->string('display_name', 150)->nullable();
    $table->string('job_title', 120)->nullable();
    $table->string('employment_type', 30);            // FULL_TIME | PART_TIME | CONTRACTOR | TEMPORARY
    $table->date('hire_date')->nullable();
    $table->date('termination_date')->nullable();
    $table->unsignedBigInteger('manager_employee_id')->nullable();
    $table->string('status', 30)->default('active');  // active | inactive | suspended | terminated
    $table->string('phone', 30)->nullable();
    $table->text('notes')->nullable();
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'employee_code', 'active_flag']);
    $table->unique(['tenant_id', 'tenant_membership_id']);
    $table->index(['tenant_id', 'status']);
    $table->index(['tenant_id', 'manager_employee_id']);
    $table->index(['tenant_id', 'first_name', 'last_name']);

    $table->foreign('manager_employee_id')->references('id')->on('employees')->restrictOnDelete();
});

tenant_fk('employees', ['tenant_memberships' => 'tenant_membership_id']);

DB::statement('ALTER TABLE employees ADD CONSTRAINT chk_employees_dates
    CHECK (termination_date IS NULL OR hire_date IS NULL OR termination_date >= hire_date)');
```

### 7.2 `employee_branch_assignments`

```bash
php artisan make:model EmployeeBranchAssignment -mfs
```

```php
Schema::create('employee_branch_assignments', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('employee_id');
    $table->unsignedBigInteger('branch_id');
    $table->boolean('is_primary')->default(false);
    $table->date('effective_from');
    $table->date('effective_until')->nullable();
    $table->string('assignment_note', 255)->nullable();
    $table->unsignedBigInteger('assigned_by_membership_id')->nullable();
    $table->timestamp('created_at', 6);
    $table->timestamp('updated_at', 6)->nullable();

    $table->unsignedTinyInteger('primary_active')
        ->storedAs('IF(is_primary = 1 AND effective_until IS NULL, 1, NULL)');

    $table->unique(['tenant_id', 'employee_id', 'branch_id', 'effective_from']);
    $table->unique(['tenant_id', 'employee_id', 'primary_active'], 'eba_one_primary');
    $table->index(['tenant_id', 'employee_id']);
    $table->index(['tenant_id', 'branch_id']);
});

tenant_fk('employee_branch_assignments', [
    'employees' => 'employee_id',
    'branches' => 'branch_id',
]);
```

### 7.3 `technician_profiles`

```bash
php artisan make:model TechnicianProfile -mfs
```

```php
Schema::create('technician_profiles', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('employee_id');
    $table->string('technician_code', 40);
    $table->boolean('can_receive_assignments')->default(true);
    $table->string('availability_status', 30)->default('available'); // AVAILABLE | BUSY | UNAVAILABLE | ON_LEAVE | SUSPENDED
    $table->unsignedSmallInteger('max_open_jobs')->default(5);
    $table->decimal('service_radius_km', 8, 2)->nullable();
    $table->text('notes')->nullable();
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'employee_id']);
    $table->unique(['tenant_id', 'technician_code']);
    $table->index(['tenant_id', 'availability_status']);
});

tenant_fk('technician_profiles', ['employees' => 'employee_id']);
```

### 7.4 `skills`

```bash
php artisan make:model Skill -mfs
```

```php
Schema::create('skills', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('code', 60);
    $table->string('name', 150);
    $table->string('category', 100)->nullable();
    $table->text('description')->nullable();
    $table->boolean('requires_certification')->default(false);
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');
    $table->unique(['tenant_id', 'code', 'active_flag']);
    $table->index(['tenant_id', 'category']);
    $table->index(['tenant_id', 'is_active']);
});

tenant_fk('skills');
```

### 7.5 `specialties`

```bash
php artisan make:model Specialty -mfs
```

```php
Schema::create('specialties', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('code', 60);
    $table->string('name', 150);
    $table->text('description')->nullable();
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');
    $table->unique(['tenant_id', 'code', 'active_flag']);
});

tenant_fk('specialties');
```

### 7.6 `employee_skills`

```bash
php artisan make:model EmployeeSkill -mfs
```

```php
Schema::create('employee_skills', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('employee_id');
    $table->unsignedBigInteger('skill_id');
    $table->string('proficiency_level', 30);          // BEGINNER | INTERMEDIATE | ADVANCED | EXPERT
    $table->unsignedSmallInteger('experience_months')->nullable();
    $table->boolean('is_verified')->default(false);
    $table->unsignedBigInteger('verified_by_employee_id')->nullable();
    $table->timestamp('verified_at', 6)->nullable();
    $table->date('valid_until')->nullable();
    $table->text('notes')->nullable();
    $table->timestamps(6);

    $table->unique(['tenant_id', 'employee_id', 'skill_id']);
    $table->index(['tenant_id', 'skill_id']);
    $table->index(['tenant_id', 'is_verified']);
    $table->index(['tenant_id', 'valid_until']);
});

tenant_fk('employee_skills', [
    'employees' => ['employee_id', 'verified_by_employee_id'],
    'skills' => 'skill_id',
]);
```

### 7.7 `employee_specialties`

```bash
php artisan make:model EmployeeSpecialty -mfs
```

```php
Schema::create('employee_specialties', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('employee_id');
    $table->unsignedBigInteger('specialty_id');
    $table->string('proficiency_level', 30);
    $table->boolean('is_primary')->default(false);
    $table->timestamps(6);

    $table->unsignedTinyInteger('primary_active')->storedAs('IF(is_primary = 1, 1, NULL)');

    $table->unique(['tenant_id', 'employee_id', 'specialty_id']);
    $table->unique(['tenant_id', 'employee_id', 'primary_active'], 'es_one_primary');
    $table->index(['tenant_id', 'specialty_id']);
});

tenant_fk('employee_specialties', [
    'employees' => 'employee_id',
    'specialties' => 'specialty_id',
]);
```

### 7.8 `employee_certifications`

```bash
php artisan make:model EmployeeCertification -mfs
```

```php
Schema::create('employee_certifications', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('employee_id');
    $table->string('certification_name', 180);
    $table->string('issuing_authority', 180)->nullable();
    $table->string('certificate_number', 100)->nullable();
    $table->date('issued_at')->nullable();
    $table->date('expires_at')->nullable();
    $table->string('verification_status', 30)->default('pending'); // PENDING | VERIFIED | REJECTED | EXPIRED
    $table->text('notes')->nullable();
    $table->unsignedBigInteger('created_by_membership_id')->nullable();
    $table->timestamps(6);

    $table->index(['tenant_id', 'employee_id']);
    $table->index(['tenant_id', 'expires_at']);
    $table->index(['tenant_id', 'verification_status']);
});

tenant_fk('employee_certifications', [
    'employees' => 'employee_id',
    'tenant_memberships' => 'created_by_membership_id',
]);
```

> Certificate scans → media collection `certifications`, not a column.

---

## 8. CRM

### 8.1 `customers`

```bash
php artisan make:model Customer -mfs
```

```php
Schema::create('customers', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('code', 40);
    $table->string('type', 20)->default('individual');  // individual | company | establishment
    $table->string('name', 200);
    $table->string('legal_name', 200)->nullable();
    $table->string('tax_registration_number', 100)->nullable();
    $table->string('phone', 30)->nullable();
    $table->string('phone_normalized', 20)->nullable();
    $table->string('whatsapp', 30)->nullable();
    $table->string('email', 190)->nullable();
    $table->decimal('credit_limit', 19, 4)->nullable();
    $table->unsignedSmallInteger('payment_terms_days')->default(0);
    $table->unsignedBigInteger('default_branch_id')->nullable();
    $table->foreignId('country_id')->nullable()->constrained('countries')->restrictOnDelete();
    $table->text('notes')->nullable();
    $table->boolean('is_active')->default(true);
    $table->unsignedBigInteger('created_by_membership_id')->nullable();
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');
    $table->unique(['tenant_id', 'code', 'active_flag']);
    $table->index(['tenant_id', 'phone_normalized']);
    $table->index(['tenant_id', 'name']);
    $table->index(['tenant_id', 'is_active']);
});

tenant_fk('customers', [
    'branches' => 'default_branch_id',
    'tenant_memberships' => 'created_by_membership_id',
]);
```

> `active_flag` is NULL for soft-deleted rows, so a deleted customer frees its `code` while active customers stay unique (§1.3). The same pattern is used on `warehouses`, `products`, `services`, `service_categories`, `customer_sites`, `skills` and `specialties`.

### 8.2 `customer_contacts`

```bash
php artisan make:model CustomerContact -mfs
```

```php
Schema::create('customer_contacts', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('customer_id');
    $table->string('name', 150);
    $table->string('job_title', 120)->nullable();
    $table->string('phone', 30)->nullable();
    $table->string('phone_normalized', 20)->nullable();
    $table->string('email', 190)->nullable();
    $table->string('role', 30)->nullable();       // site_manager | accountant | owner
    $table->boolean('is_primary')->default(false);
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);

    $table->unsignedTinyInteger('primary_active')->storedAs('IF(is_primary = 1 AND is_active = 1, 1, NULL)');

    $table->unique(['tenant_id', 'customer_id', 'primary_active'], 'cc_one_primary');
    $table->index(['tenant_id', 'customer_id']);
    $table->index(['tenant_id', 'phone_normalized']);
});

tenant_fk('customer_contacts', ['customers' => 'customer_id']);
```

### 8.3 `customer_addresses`

```bash
php artisan make:model CustomerAddress -mfs
```

```php
Schema::create('customer_addresses', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('customer_id');
    $table->string('label', 100)->nullable();      // home | office | warehouse
    $table->string('city', 100)->nullable();
    $table->string('district', 100)->nullable();
    $table->text('address_line')->nullable();
    $table->decimal('latitude', 10, 7)->nullable();
    $table->decimal('longitude', 10, 7)->nullable();
    $table->boolean('is_default_billing')->default(false);
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);

    $table->index(['tenant_id', 'customer_id']);
});

tenant_fk('customer_addresses', ['customers' => 'customer_id']);
```

### 8.4 `customer_sites`

```bash
php artisan make:model CustomerSite -mfs
```

```php
Schema::create('customer_sites', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('customer_id');
    $table->unsignedBigInteger('customer_address_id')->nullable();
    $table->string('code', 40);
    $table->string('name', 150);
    $table->string('building', 100)->nullable();
    $table->string('floor', 50)->nullable();
    $table->string('apartment', 50)->nullable();
    $table->text('access_instructions')->nullable();
    $table->string('site_contact_name', 150)->nullable();
    $table->string('site_contact_phone', 30)->nullable();
    $table->decimal('latitude', 10, 7)->nullable();
    $table->decimal('longitude', 10, 7)->nullable();
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');
    $table->unique(['tenant_id', 'code', 'active_flag']);
    $table->index(['tenant_id', 'customer_id']);
});

tenant_fk('customer_sites', [
    'customers' => 'customer_id',
    'customer_addresses' => 'customer_address_id',
]);
```

### 8.5 `customer_interactions`

```bash
php artisan make:model CustomerInteraction -mfs
```

```php
Schema::create('customer_interactions', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('customer_id');
    $table->unsignedBigInteger('customer_site_id')->nullable();
    $table->string('channel', 20);                 // call | visit | whatsapp | email | note
    $table->string('direction', 20)->nullable();   // inbound | outbound
    $table->string('subject', 200)->nullable();
    $table->text('body')->nullable();
    $table->string('outcome', 50)->nullable();
    $table->date('next_action_date')->nullable();
    $table->unsignedBigInteger('created_by_membership_id')->nullable();
    $table->timestamp('occurred_at', 6);
    $table->timestamps(6);

    $table->index(['tenant_id', 'customer_id', 'occurred_at']);
    $table->index(['tenant_id', 'next_action_date']);
});

tenant_fk('customer_interactions', [
    'customers' => 'customer_id',
    'customer_sites' => 'customer_site_id',
    'tenant_memberships' => 'created_by_membership_id',
]);
```

---

## 9. Catalog

### 9.1 `service_categories`

```bash
php artisan make:model ServiceCategory -mfs
```

```php
Schema::create('service_categories', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('parent_id')->nullable();
    $table->string('code', 60);
    $table->string('name', 150);
    $table->text('description')->nullable();
    $table->unsignedSmallInteger('sort_order')->default(0);
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');
    $table->unique(['tenant_id', 'code', 'active_flag']);
    $table->index(['tenant_id', 'parent_id']);

    $table->foreign('parent_id')->references('id')->on('service_categories')->restrictOnDelete();
});

tenant_fk('service_categories');
```

### 9.2 `services`

```bash
php artisan make:model Service -mfs
```

```php
Schema::create('services', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('service_category_id');
    $table->string('code', 60);
    $table->string('name', 180);
    $table->text('description')->nullable();
    $table->unsignedSmallInteger('duration_minutes')->default(60);
    $table->decimal('base_price', 19, 4)->default(0);
    $table->unsignedBigInteger('tax_rate_id')->nullable();
    $table->boolean('is_tax_inclusive')->default(false);
    $table->boolean('requires_booking_approval')->default(false);
    $table->boolean('requires_site_visit')->default(false);
    $table->unsignedSmallInteger('warranty_days')->default(0);
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');
    $table->unique(['tenant_id', 'code', 'active_flag']);
    $table->index(['tenant_id', 'service_category_id']);
    $table->index(['tenant_id', 'is_active']);
});

tenant_fk('services', ['service_categories' => 'service_category_id']);
```

### 9.3 `service_skills` (required skills per service)

```bash
php artisan make:model ServiceSkill -m
```

```php
Schema::create('service_skills', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('service_id');
    $table->unsignedBigInteger('skill_id');
    $table->boolean('is_required')->default(true);

    $table->unique(['tenant_id', 'service_id', 'skill_id']);
});

tenant_fk('service_skills', [
    'services' => 'service_id',
    'skills' => 'skill_id',
]);
```

### 9.4 `tax_rates`

```bash
php artisan make:model TaxRate -mfs
```

```php
Schema::create('tax_rates', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('code', 40);                    // VAT14
    $table->string('name', 100);
    $table->decimal('rate', 9, 6);                 // 0.140000
    $table->boolean('is_inclusive')->default(false);
    $table->boolean('is_default')->default(false);
    $table->date('effective_from')->nullable();
    $table->date('effective_to')->nullable();
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'code']);
});

tenant_fk('tax_rates');
```

> `services.tax_rate_id` is filled after tax rates exist — add its composite FK in a follow-up migration:
> `tenant_fk` style: `ALTER TABLE services ADD CONSTRAINT ... FOREIGN KEY (tenant_id, tax_rate_id) REFERENCES tax_rates(tenant_id, id)`.

---

## 10. Bookings

### 10.1 `bookings`

```bash
php artisan make:model Booking -mfs
```

```php
Schema::create('bookings', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('booking_number', 40);
    $table->unsignedBigInteger('branch_id');
    $table->unsignedBigInteger('customer_id');
    $table->unsignedBigInteger('customer_site_id')->nullable();
    $table->string('source', 20)->default('staff');   // staff | portal | whatsapp | phone | api
    $table->string('status', 30)->default('requested'); // requested | pending_approval | approved | rejected | scheduled | converted | cancelled | expired
    $table->string('mode', 20)->default('approval');  // approval | direct
    $table->date('requested_date');
    $table->timestamp('preferred_start_at', 6)->nullable();
    $table->timestamp('preferred_end_at', 6)->nullable();
    $table->timestamp('scheduled_start_at', 6)->nullable();
    $table->timestamp('scheduled_end_at', 6)->nullable();
    $table->text('description')->nullable();
    $table->text('staff_notes')->nullable();
    $table->string('rejection_reason', 255)->nullable();
    $table->timestamp('approved_at', 6)->nullable();
    $table->unsignedBigInteger('approved_by_membership_id')->nullable();
    $table->unsignedBigInteger('converted_work_order_id')->nullable();
    $table->unsignedBigInteger('created_by_membership_id')->nullable();
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'booking_number']);
    $table->index(['tenant_id', 'branch_id', 'status']);
    $table->index(['tenant_id', 'customer_id']);
    $table->index(['tenant_id', 'scheduled_start_at']);
});

tenant_fk('bookings', [
    'branches' => 'branch_id',
    'customers' => 'customer_id',
    'customer_sites' => 'customer_site_id',
    'tenant_memberships' => 'created_by_membership_id',
]);
```

### 10.2 `booking_services`

```bash
php artisan make:model BookingService -mfs
```

```php
Schema::create('booking_services', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('booking_id');
    $table->unsignedBigInteger('service_id');
    $table->decimal('quantity', 20, 6)->default(1);
    $table->decimal('unit_price', 19, 4)->default(0);
    $table->decimal('discount_amount', 19, 4)->default(0);
    $table->text('notes')->nullable();

    $table->index(['tenant_id', 'booking_id']);
});

tenant_fk('booking_services', [
    'bookings' => 'booking_id',
    'services' => 'service_id',
]);
```

### 10.3 `booking_status_history`

```bash
php artisan make:model BookingStatusHistory -m
```

```php
Schema::create('booking_status_history', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('booking_id');
    $table->string('from_status', 30)->nullable();
    $table->string('to_status', 30);
    $table->string('reason', 255)->nullable();
    $table->unsignedBigInteger('changed_by_membership_id')->nullable();
    $table->timestamp('created_at', 6);

    $table->index(['tenant_id', 'booking_id', 'created_at']);
});

tenant_fk('booking_status_history', ['bookings' => 'booking_id']);
```

---

## 11. Work orders & visits

### 11.1 `work_orders`

```bash
php artisan make:model WorkOrder -mfs
```

```php
Schema::create('work_orders', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('work_order_number', 40);
    $table->unsignedBigInteger('branch_id');
    $table->unsignedBigInteger('customer_id');
    $table->unsignedBigInteger('customer_site_id')->nullable();
    $table->unsignedBigInteger('booking_id')->nullable();
    $table->string('source', 20)->default('manual');   // booking | manual | contract | recurring
    $table->string('type', 20)->default('repair');     // repair | maintenance | installation | inspection
    $table->string('priority', 20)->default('normal'); // low | normal | high | urgent
    $table->string('status', 30)->default('draft');
    // draft | scheduled | assigned | in_progress | pending_parts | pending_approval | completed | cancelled
    $table->string('title', 200);
    $table->text('description')->nullable();
    $table->text('customer_complaint')->nullable();
    $table->text('technician_diagnosis')->nullable();
    $table->text('internal_notes')->nullable();
    $table->timestamp('scheduled_start_at', 6)->nullable();
    $table->timestamp('scheduled_end_at', 6)->nullable();
    $table->timestamp('sla_due_at', 6)->nullable();
    $table->timestamp('started_at', 6)->nullable();
    $table->timestamp('completed_at', 6)->nullable();
    $table->timestamp('cancelled_at', 6)->nullable();
    $table->string('cancellation_reason', 255)->nullable();
    $table->decimal('subtotal', 19, 4)->default(0);
    $table->decimal('discount_amount', 19, 4)->default(0);
    $table->decimal('tax_amount', 19, 4)->default(0);
    $table->decimal('total_amount', 19, 4)->default(0);
    $table->unsignedBigInteger('created_by_membership_id')->nullable();
    $table->unsignedInteger('version')->default(1);    // optimistic lock for offline edits
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'work_order_number']);
    $table->index(['tenant_id', 'branch_id', 'status']);
    $table->index(['tenant_id', 'customer_id']);
    $table->index(['tenant_id', 'status', 'scheduled_start_at']);
    $table->index(['tenant_id', 'sla_due_at']);
});

tenant_fk('work_orders', [
    'branches' => 'branch_id',
    'customers' => 'customer_id',
    'customer_sites' => 'customer_site_id',
    'bookings' => 'booking_id',
    'tenant_memberships' => 'created_by_membership_id',
]);
```

### 11.2 `work_order_items`

```bash
php artisan make:model WorkOrderItem -mfs
```

```php
Schema::create('work_order_items', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('work_order_id');
    $table->string('item_type', 20);                  // service | part | custom
    $table->unsignedBigInteger('service_id')->nullable();
    $table->unsignedBigInteger('product_id')->nullable();
    $table->string('description', 255);
    $table->decimal('quantity', 20, 6)->default(1);
    $table->decimal('unit_price', 19, 4)->default(0);
    $table->unsignedBigInteger('tax_rate_id')->nullable();
    $table->decimal('tax_amount', 19, 4)->default(0);
    $table->decimal('discount_amount', 19, 4)->default(0);
    $table->decimal('line_total', 19, 4)->default(0);
    $table->unsignedSmallInteger('sort_order')->default(0);
    $table->timestamps(6);

    $table->index(['tenant_id', 'work_order_id']);
});

tenant_fk('work_order_items', [
    'work_orders' => 'work_order_id',
    'services' => 'service_id',
]);
```

### 11.3 `work_order_status_history`

```bash
php artisan make:model WorkOrderStatusHistory -m
```

```php
Schema::create('work_order_status_history', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('work_order_id');
    $table->string('from_status', 30)->nullable();
    $table->string('to_status', 30);
    $table->string('reason', 255)->nullable();
    $table->unsignedBigInteger('changed_by_membership_id')->nullable();
    $table->timestamp('created_at', 6);

    $table->index(['tenant_id', 'work_order_id', 'created_at']);
});

tenant_fk('work_order_status_history', ['work_orders' => 'work_order_id']);
```

### 11.4 `work_order_assignments`

```bash
php artisan make:model WorkOrderAssignment -mfs
```

```php
Schema::create('work_order_assignments', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('work_order_id');
    $table->unsignedBigInteger('technician_profile_id');
    $table->unsignedBigInteger('branch_id');
    $table->string('role', 20)->default('lead');      // lead | assistant
    $table->string('status', 30)->default('assigned'); // assigned | accepted | declined | completed | cancelled
    $table->timestamp('assigned_at', 6);
    $table->timestamp('accepted_at', 6)->nullable();
    $table->timestamp('declined_at', 6)->nullable();
    $table->string('decline_reason', 255)->nullable();
    $table->unsignedBigInteger('assigned_by_membership_id')->nullable();
    $table->timestamps(6);

    $table->unsignedTinyInteger('active_flag')->storedAs("IF(status IN ('assigned','accepted'), 1, NULL)");

    $table->unique(['tenant_id', 'work_order_id', 'technician_profile_id', 'active_flag'], 'woa_one_active');
    $table->index(['tenant_id', 'technician_profile_id', 'status']);
    $table->index(['tenant_id', 'branch_id']);
});

tenant_fk('work_order_assignments', [
    'work_orders' => 'work_order_id',
    'technician_profiles' => 'technician_profile_id',
    'branches' => 'branch_id',
]);
```

### 11.5 `visits`

```bash
php artisan make:model Visit -mfs
```

```php
Schema::create('visits', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('visit_number', 40);
    $table->unsignedBigInteger('work_order_id');
    $table->unsignedBigInteger('branch_id');
    $table->unsignedBigInteger('technician_profile_id')->nullable();
    $table->unsignedSmallInteger('sequence_number')->default(1);
    $table->string('status', 30)->default('scheduled'); // scheduled | en_route | arrived | in_progress | completed | cancelled | rescheduled
    $table->timestamp('scheduled_start_at', 6)->nullable();
    $table->timestamp('scheduled_end_at', 6)->nullable();
    $table->timestamp('arrived_at', 6)->nullable();
    $table->timestamp('started_at', 6)->nullable();
    $table->timestamp('completed_at', 6)->nullable();
    $table->unsignedInteger('travel_minutes')->nullable();
    $table->text('completion_notes')->nullable();
    $table->boolean('customer_present')->default(true);
    $table->unsignedBigInteger('created_by_membership_id')->nullable();
    $table->unsignedInteger('version')->default(1);
    $table->timestamps(6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'visit_number']);
    $table->unique(['tenant_id', 'work_order_id', 'sequence_number']);
    $table->index(['tenant_id', 'technician_profile_id', 'scheduled_start_at']);
    $table->index(['tenant_id', 'branch_id', 'status']);
});

tenant_fk('visits', [
    'work_orders' => 'work_order_id',
    'branches' => 'branch_id',
    'technician_profiles' => 'technician_profile_id',
]);
```

### 11.6 `work_logs`

```bash
php artisan make:model WorkLog -mfs
```

```php
Schema::create('work_logs', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('work_order_id');
    $table->unsignedBigInteger('visit_id')->nullable();
    $table->unsignedBigInteger('technician_profile_id');
    $table->string('log_type', 20)->default('work');   // travel | work | break
    $table->timestamp('started_at', 6);
    $table->timestamp('ended_at', 6)->nullable();
    $table->unsignedInteger('duration_minutes')->nullable();
    $table->text('description')->nullable();
    $table->string('source', 20)->default('online');   // online | offline | manual
    $table->timestamps(6);

    $table->index(['tenant_id', 'work_order_id']);
    $table->index(['tenant_id', 'technician_profile_id', 'started_at']);
});

tenant_fk('work_logs', [
    'work_orders' => 'work_order_id',
    'visits' => 'visit_id',
    'technician_profiles' => 'technician_profile_id',
]);
```

---

## 12. Parts (minimal inventory)

> Enough for Phase 1: parts on a work order, which warehouse they came from, and an auditable movement. Full purchasing/valuation → later.

### 12.1 `warehouses`

```bash
php artisan make:model Warehouse -mfs
```

```php
Schema::create('warehouses', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('branch_id')->nullable();
    $table->unsignedBigInteger('technician_profile_id')->nullable(); // van stock
    $table->string('code', 40);
    $table->string('name', 150);
    $table->string('type', 20)->default('branch');   // branch | van | central
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');
    $table->unique(['tenant_id', 'code', 'active_flag']);
});

tenant_fk('warehouses', [
    'branches' => 'branch_id',
    'technician_profiles' => 'technician_profile_id',
]);
```

### 12.2 `products`

```bash
php artisan make:model Product -mfs
```

```php
Schema::create('products', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('code', 60);
    $table->string('name', 180);
    $table->string('barcode', 100)->nullable();
    $table->string('type', 20)->default('part');       // part | consumable | service_item
    $table->string('uom', 20)->default('pcs');
    $table->decimal('cost_price', 19, 4)->default(0);
    $table->decimal('sale_price', 19, 4)->default(0);
    $table->unsignedBigInteger('tax_rate_id')->nullable();
    $table->decimal('min_stock', 20, 6)->default(0);
    $table->boolean('is_serial_tracked')->default(false);
    $table->boolean('is_active')->default(true);
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unsignedTinyInteger('active_flag')->storedAs('IF(deleted_at IS NULL, 1, NULL)');
    $table->unique(['tenant_id', 'code', 'active_flag']);
    $table->index(['tenant_id', 'barcode']);
    $table->index(['tenant_id', 'name']);
});

tenant_fk('products');
```

### 12.3 `stock_balances`

```bash
php artisan make:model StockBalance -m
```

```php
Schema::create('stock_balances', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('warehouse_id');
    $table->unsignedBigInteger('product_id');
    $table->decimal('quantity_on_hand', 20, 6)->default(0);
    $table->decimal('quantity_reserved', 20, 6)->default(0);
    $table->decimal('average_cost', 19, 4)->default(0);
    $table->timestamps(6);

    $table->unique(['tenant_id', 'warehouse_id', 'product_id']);
});

tenant_fk('stock_balances', [
    'warehouses' => 'warehouse_id',
    'products' => 'product_id',
]);
```

### 12.4 `stock_movements` — immutable ledger

```bash
php artisan make:model StockMovement -m
```

```php
Schema::create('stock_movements', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('warehouse_id');
    $table->unsignedBigInteger('product_id');
    $table->string('movement_type', 30);   // receipt | issue | transfer_in | transfer_out | adjustment | consumption | return
    $table->decimal('quantity', 20, 6);    // positive in, negative out
    $table->decimal('unit_cost', 19, 4)->default(0);
    $table->string('source_type', 60)->nullable();   // work_order | transfer | count
    $table->unsignedBigInteger('source_id')->nullable();
    $table->string('reference', 100)->nullable();
    $table->text('notes')->nullable();
    $table->unsignedBigInteger('created_by_membership_id')->nullable();
    $table->timestamp('occurred_at', 6);
    $table->timestamp('created_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->index(['tenant_id', 'warehouse_id', 'product_id', 'occurred_at']);
    $table->index(['tenant_id', 'source_type', 'source_id']);
});

tenant_fk('stock_movements', [
    'warehouses' => 'warehouse_id',
    'products' => 'product_id',
]);
```

### 12.5 `work_order_parts`

```bash
php artisan make:model WorkOrderPart -mfs
```

```php
Schema::create('work_order_parts', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('work_order_id');
    $table->unsignedBigInteger('visit_id')->nullable();
    $table->unsignedBigInteger('product_id');
    $table->unsignedBigInteger('warehouse_id');
    $table->unsignedBigInteger('stock_movement_id')->nullable();
    $table->decimal('quantity', 20, 6);
    $table->decimal('unit_cost', 19, 4)->default(0);
    $table->decimal('unit_price', 19, 4)->default(0);
    $table->string('serial_number', 100)->nullable();
    $table->string('status', 30)->default('used');   // reserved | used | returned
    $table->unsignedBigInteger('added_by_membership_id')->nullable();
    $table->timestamps(6);

    $table->index(['tenant_id', 'work_order_id']);
    $table->index(['tenant_id', 'product_id']);
});

tenant_fk('work_order_parts', [
    'work_orders' => 'work_order_id',
    'visits' => 'visit_id',
    'products' => 'product_id',
    'warehouses' => 'warehouse_id',
    'stock_movements' => 'stock_movement_id',
]);
```

---

## 13. Financial

### 13.1 `invoices`

```bash
php artisan make:model Invoice -mfs
```

```php
Schema::create('invoices', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('invoice_number', 40);
    $table->unsignedBigInteger('branch_id');
    $table->unsignedBigInteger('customer_id');
    $table->unsignedBigInteger('work_order_id')->nullable();
    $table->unsignedBigInteger('booking_id')->nullable();
    $table->string('status', 30)->default('draft');   // draft | issued | partially_paid | paid | overdue | void
    $table->date('issue_date');
    $table->date('due_date')->nullable();
    $table->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
    $table->decimal('exchange_rate', 20, 10)->default(1);
    $table->decimal('subtotal', 19, 4)->default(0);
    $table->decimal('discount_amount', 19, 4)->default(0);
    $table->decimal('tax_amount', 19, 4)->default(0);
    $table->decimal('total_amount', 19, 4)->default(0);
    $table->decimal('paid_amount', 19, 4)->default(0);
    $table->decimal('balance_amount', 19, 4)->default(0);
    $table->boolean('is_tax_inclusive')->default(false);
    $table->text('notes')->nullable();
    $table->string('void_reason', 255)->nullable();
    $table->timestamp('voided_at', 6)->nullable();
    $table->timestamp('issued_at', 6)->nullable();
    $table->unsignedBigInteger('created_by_membership_id')->nullable();
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'invoice_number']);
    $table->index(['tenant_id', 'customer_id', 'status']);
    $table->index(['tenant_id', 'branch_id', 'issue_date']);
    $table->index(['tenant_id', 'status', 'due_date']);
});

tenant_fk('invoices', [
    'branches' => 'branch_id',
    'customers' => 'customer_id',
    'work_orders' => 'work_order_id',
    'bookings' => 'booking_id',
]);
```

### 13.2 `invoice_items`

```bash
php artisan make:model InvoiceItem -mfs
```

```php
Schema::create('invoice_items', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('invoice_id');
    $table->string('item_type', 20)->default('service'); // service | part | custom
    $table->unsignedBigInteger('service_id')->nullable();
    $table->unsignedBigInteger('product_id')->nullable();
    $table->string('description', 255);
    $table->decimal('quantity', 20, 6)->default(1);
    $table->decimal('unit_price', 19, 4)->default(0);
    $table->unsignedBigInteger('tax_rate_id')->nullable();
    $table->decimal('tax_rate_value', 9, 6)->default(0);  // snapshot
    $table->decimal('tax_amount', 19, 4)->default(0);
    $table->decimal('discount_amount', 19, 4)->default(0);
    $table->decimal('line_total', 19, 4)->default(0);
    $table->unsignedSmallInteger('sort_order')->default(0);

    $table->index(['tenant_id', 'invoice_id']);
});

tenant_fk('invoice_items', [
    'invoices' => 'invoice_id',
    'services' => 'service_id',
    'products' => 'product_id',
]);
```

### 13.3 `payments`

```bash
php artisan make:model Payment -mfs
```

```php
Schema::create('payments', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->string('payment_number', 40);
    $table->unsignedBigInteger('branch_id');
    $table->unsignedBigInteger('customer_id');
    $table->string('direction', 20)->default('in');   // in | out
    $table->string('method', 30);                     // cash | bank_transfer | wallet | card | cheque
    $table->string('status', 30)->default('received'); // received | cleared | bounced | refunded | cancelled
    $table->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
    $table->decimal('exchange_rate', 20, 10)->default(1);
    $table->decimal('amount', 19, 4);
    $table->decimal('allocated_amount', 19, 4)->default(0);
    $table->decimal('unallocated_amount', 19, 4)->default(0);
    $table->string('reference', 100)->nullable();
    $table->unsignedBigInteger('technician_profile_id')->nullable();  // cash collected in the field
    $table->unsignedBigInteger('received_by_membership_id')->nullable();
    $table->timestamp('paid_at', 6);
    $table->text('notes')->nullable();
    $table->timestamps(6);
    $table->softDeletes('deleted_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'payment_number']);
    $table->index(['tenant_id', 'customer_id', 'paid_at']);
    $table->index(['tenant_id', 'branch_id', 'paid_at']);
});

tenant_fk('payments', [
    'branches' => 'branch_id',
    'customers' => 'customer_id',
    'technician_profiles' => 'technician_profile_id',
]);
```

### 13.4 `payment_allocations`

```bash
php artisan make:model PaymentAllocation -m
```

```php
Schema::create('payment_allocations', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('payment_id');
    $table->unsignedBigInteger('invoice_id');
    $table->decimal('amount', 19, 4);
    $table->timestamp('created_at', 6);

    $table->unique(['tenant_id', 'payment_id', 'invoice_id']);
    $table->index(['tenant_id', 'invoice_id']);
});

tenant_fk('payment_allocations', [
    'payments' => 'payment_id',
    'invoices' => 'invoice_id',
]);
```

> `invoices.paid_amount` / `balance_amount` are **derived** — recompute inside the same transaction as the allocation, and never trust a form value.

---

## 14. Offline sync

### 14.1 `devices`

```bash
php artisan make:model Device -mfs
```

```php
Schema::create('devices', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->foreignId('user_id')->constrained()->restrictOnDelete();
    $table->uuid('device_uuid');
    $table->string('device_name', 150)->nullable();
    $table->string('platform', 30)->nullable();
    $table->string('app_version', 50)->nullable();
    $table->string('os_version', 100)->nullable();
    $table->string('last_ip', 45)->nullable();
    $table->timestamp('last_seen_at', 6)->nullable();
    $table->timestamp('last_sync_at', 6)->nullable();
    $table->string('status', 30)->default('active');   // active | revoked
    $table->timestamp('revoked_at', 6)->nullable();
    $table->timestamps(6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'device_uuid']);
    $table->index(['tenant_id', 'status']);
});

tenant_fk('devices');
```

### 14.2 `sync_batches`

```bash
php artisan make:model SyncBatch -mfs
```

```php
Schema::create('sync_batches', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('device_id');
    $table->foreignId('user_id')->constrained()->restrictOnDelete();
    $table->uuid('batch_uuid');
    $table->unsignedInteger('operation_count')->default(0);
    $table->unsignedInteger('processed_count')->default(0);
    $table->unsignedInteger('failed_count')->default(0);
    $table->string('status', 30)->default('received'); // received | processing | completed | failed | partial
    $table->timestamp('client_sent_at', 6)->nullable();
    $table->timestamp('received_at', 6)->nullable();
    $table->timestamp('processed_at', 6)->nullable();
    $table->timestamps(6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'batch_uuid']);
    $table->index(['tenant_id', 'status']);
});

tenant_fk('sync_batches', ['devices' => 'device_id']);
```

### 14.3 `sync_operations`

```bash
php artisan make:model SyncOperation -mfs
```

```php
Schema::create('sync_operations', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('sync_batch_id');
    $table->unsignedBigInteger('device_id');
    $table->uuid('operation_uuid');
    $table->unsignedBigInteger('sequence_number');
    $table->string('entity_type', 100);
    $table->char('entity_public_id', 26);
    $table->string('operation_type', 50);      // create | update | delete | transition
    $table->json('payload');
    $table->json('result_payload')->nullable(); // the exact response to replay on retry
    $table->timestamp('client_created_at', 6)->nullable();
    $table->timestamp('server_received_at', 6);
    $table->timestamp('applied_at', 6)->nullable();
    $table->timestamp('processed_at', 6)->nullable();
    $table->string('status', 30)->default('pending'); // pending | applied | rejected | conflict | duplicate
    $table->string('error_code', 100)->nullable();
    $table->text('error_message')->nullable();
    $table->timestamp('created_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'operation_uuid']);
    $table->unique(['tenant_id', 'device_id', 'sequence_number']);
    $table->index(['tenant_id', 'sync_batch_id']);
    $table->index(['tenant_id', 'status']);
});

tenant_fk('sync_operations', [
    'sync_batches' => 'sync_batch_id',
    'devices' => 'device_id',
]);
```

### 14.4 `sync_conflicts`

```bash
php artisan make:model SyncConflict -mfs
```

```php
Schema::create('sync_conflicts', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('sync_operation_id');
    $table->string('entity_type', 100);
    $table->char('entity_public_id', 26);
    $table->string('conflict_type', 100);      // VERSION_MISMATCH | STALE_WRITE | DUPLICATE | MISSING_PARENT | OUT_OF_ORDER
    $table->json('server_snapshot')->nullable();
    $table->json('client_snapshot')->nullable();
    $table->string('resolution_strategy', 50)->nullable(); // server_wins | client_wins | merged | manual
    $table->unsignedBigInteger('resolved_by_user_id')->nullable();
    $table->timestamp('resolved_at', 6)->nullable();
    $table->string('status', 30)->default('open');         // open | in_review | resolved | ignored
    $table->timestamps(6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->index(['tenant_id', 'status']);
    $table->index(['tenant_id', 'entity_type', 'entity_public_id']);
});

tenant_fk('sync_conflicts', ['sync_operations' => 'sync_operation_id']);
```

### 14.5 `sync_server_events` — delta feed for devices

```bash
php artisan make:model SyncServerEvent -m
```

```php
Schema::create('sync_server_events', function (Blueprint $table) {
    $table->id();                                 // = sequence_number (cursor)
    $table->unsignedBigInteger('tenant_id');
    $table->ulid('public_id');
    $table->unsignedBigInteger('sequence_number'); // copy of id, immutable
    $table->string('entity_type', 100);
    $table->char('entity_public_id', 26);
    $table->string('event_type', 100);            // created | updated | deleted | status_changed
    $table->json('payload')->nullable();
    $table->timestamp('created_at', 6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'public_id']);
    $table->unique(['tenant_id', 'sequence_number']);
});

tenant_fk('sync_server_events');
```

> Written **in the same transaction** as the domain write (transactional outbox). `sequence_number = id` removes the need for a per-tenant counter and any lock contention.

### 14.6 `device_sync_cursors`

```bash
php artisan make:model DeviceSyncCursor -m
```

```php
Schema::create('device_sync_cursors', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('tenant_id');
    $table->unsignedBigInteger('device_id');
    $table->string('resource_type', 100);          // work_orders | visits | customers
    $table->unsignedBigInteger('last_server_sequence')->default(0);
    $table->timestamp('last_synced_at', 6)->nullable();
    $table->timestamps(6);

    $table->unique(['tenant_id', 'id']);
    $table->unique(['tenant_id', 'device_id', 'resource_type']);
});

tenant_fk('device_sync_cursors', ['devices' => 'device_id']);
```

---

## 15. Tables you must NOT create

| Table | Why |
|---|---|
| `media` | Owned by `spatie/laravel-medialibrary`. Add `tenant_id` via a migration and a per-tenant path prefix; never create a parallel `attachments` table. |
| `taggables`, `tags` | Owned by `spatie/laravel-tags`. |
| `personal_access_tokens` | Sanctum. |
| `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` | Framework. |
| `password_reset_tokens`, `passkeys`, `two_factor_*` | Starter kit + Fortify. |
| `notifications` | Laravel notifications (Phase 2 when channels ship). |
| `roles` / `permissions` from spatie | **Conflict:** `spatie/laravel-permission` + `filament-shield` are installed and create global tables. Phase 1 uses the tenant-scoped tables in §5. Either remove those packages, or confine Shield to the Platform panel only. Do not run both RBAC systems. |

---

## 16. Deferred to later phases

Shifts & attendance, holidays, leaves, assets, service areas, price lists, packages, checklists, agreements, credit notes, procurement, warehouses beyond basics, stock counts/transfers, full General Ledger, e-invoicing, customer portal, notifications, webhooks, custom fields.

Tables already sketched in the master spec but **not** in Phase 1: `shift_templates`, `work_schedule_templates`, `employee_work_schedules`, `shift_assignments`, `attendance_*`, `assets`, `suppliers`, `purchase_*`, `journal_*`, `chart_of_accounts`.

---

## 17. Migration run order

```text
01 reference        countries, currencies, timezones
02 platform         plans, plan_prices, features, plan_features,
                    platform_roles, platform_permissions,
                    platform_role_permissions, platform_user_roles
03 tenancy          tenants, tenant_settings, tenant_subscriptions
04 identity         users (alter), tenant_memberships, branches,
                    membership_branches, permissions, roles,
                    role_permissions, membership_role_assignments
05 operations       document_sequences, audit_logs
06 staff            employees, employee_branch_assignments,
                    technician_profiles, skills, specialties,
                    employee_skills, employee_specialties,
                    employee_certifications
07 crm              customers, customer_contacts, customer_addresses,
                    customer_sites, customer_interactions
08 catalog          service_categories, services, service_skills, tax_rates
09 bookings         bookings, booking_services, booking_status_history
10 field ops        work_orders, work_order_items, work_order_status_history,
                    work_order_assignments, visits, work_logs
11 parts            warehouses, products, stock_balances, stock_movements,
                    work_order_parts
12 finance          invoices, invoice_items, payments, payment_allocations
13 offline          devices, sync_batches, sync_operations, sync_conflicts,
                    sync_server_events, device_sync_cursors
```

**Before you write a single model:** add the `tax_rate_id` composite FK on `services`, `products` and `work_order_items` in a follow-up migration (they are created before `tax_rates`).
