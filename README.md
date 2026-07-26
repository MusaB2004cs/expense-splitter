# Gatta (قطّة) — Expense Splitting REST API

A production-deployed RESTful API for splitting and settling shared group expenses (Splitwise-style), API-only by design. It tracks who paid what within a group, calculates each member's net balance, and computes the minimum set of payments needed to settle up.

**Live API Documentation:** https://expense-splitter.freehosting.dev/docs

---

## Features

- **Greedy debt-simplification algorithm** — iteratively matches the largest debtor to the largest creditor, collapsing tangled group debts into the fewest possible transfers.
- **Token-based authentication** with Laravel Sanctum and scoped role permissions — member management, edits, and deletions are restricted to group creators.
- **Transactional integrity** — multi-row expense splits are wrapped in database transactions, with balance logic isolated in a dedicated service layer to prevent partial writes from corrupting group balances.
- **Balance engine** — each member's balance = total paid − total owed; all balances always sum to zero. Settlements are modeled as reverse transactions within the same formula.
- **21 versioned REST endpoints** under an `/api/v1` namespace, with API Resources for consistent response shaping.
- **Auto-generated interactive documentation** via Scribe.

---

## Tech Stack

- **Framework:** Laravel 12
- **Language:** PHP 8.2
- **Database:** MySQL
- **Auth:** Laravel Sanctum
- **Docs:** Scribe

---

## Database Schema

Six relational tables:

| Table | Purpose |
|-------|---------|
| `users` | Registered users |
| `groups` | Expense-sharing groups |
| `group_user` | Pivot — many-to-many between users and groups |
| `expenses` | Expenses logged within a group |
| `expense_shares` | Each member's share of an expense |
| `settlements` | Recorded payments to settle balances |

**Relationships:** users ↔ groups (many-to-many), group → expenses (one-to-many), expense → shares (one-to-many).

---

## Getting Started

```bash
# Clone the repository
git clone https://github.com/MusaB2004cs/expense-splitter.git
cd expense-splitter

# Install dependencies
composer install

# Set up environment
cp .env.example .env
php artisan key:generate

# Configure your database credentials in .env, then run migrations
php artisan migrate

# Serve the application
php artisan serve
```

---

## API Overview

All endpoints are versioned under `/api/v1`. Full interactive documentation — including request/response examples and a live "try it" console — is available at:

**https://expense-splitter.freehosting.dev/docs**