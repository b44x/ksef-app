# ksef-app

A self-hosted application (and, later, a desktop app for Windows and macOS) for working with the Polish
**National e-Invoice System (KSeF)**: issue invoices, receive them, follow their status and keep the documents.

It is built on [`b44x/ksef-php`](https://github.com/b44x/ksef-php), the PHP SDK for KSeF API 2.0, so it speaks the
protocol the same way the SDK does: encryption, XAdES signing, schema validation, retries without duplicates.

> **Status: early development.** Nothing here is ready for production use yet. See the [roadmap](docs/ROADMAP.md).

## Screenshots

| Dashboard | Invoice draft |
| --- | --- |
| ![Dashboard](docs/screenshots/02-dashboard.png) | ![Invoice draft](docs/screenshots/08-invoice-draft.png) |
| **Polish, same screen** | **Dark theme (follows the system)** |
| ![Szkic faktury](docs/screenshots/09-invoice-draft-pl.png) | ![Dark theme](docs/screenshots/13-invoice-draft-dark.png) |
| **Accepted by KSeF, with its number and UPO** | **Purchase invoices from KSeF** |
| ![Accepted by KSeF](docs/screenshots/18-invoice-accepted.png) | ![Purchases](docs/screenshots/21-purchases.png) |
| **On a phone** | **When KSeF is down** |
| ![Mobile](docs/screenshots/14-invoice-draft-mobile.png) | ![Availability banner](docs/screenshots/25-availability-banner.png) |
| **An offline invoice with its two QR codes** | **Choosing why to issue offline** |
| ![Offline invoice](docs/screenshots/27-invoice-offline.png) | ![Offline dialog](docs/screenshots/28-issue-offline-dialog.png) |
| **The printed invoice (PDF), in Polish or English** | **Three layouts, your colour, font and logo** |
| ![PDF](docs/screenshots/29-invoice-pdf.png) | ![Templates](docs/screenshots/30-invoice-templates.png) |
| **Dashboard: sales, receivables, overdue** | **Reports: VAT by rate, customers, ageing** |
| ![Dashboard](docs/screenshots/31-dashboard.png) | ![Reports](docs/screenshots/32-reports.png) |
| **Invoices with payment state, filters and search** | **API tokens and webhooks** |
| ![Invoices](docs/screenshots/33-invoice-list.png) | ![Integrations](docs/screenshots/34-integrations.png) |

The totals next to the lines are computed by the SDK as you type, never in the browser.

### The real flow, start to finish

[![From first launch to an issued invoice: click for the MP4](docs/media/flow.gif)](docs/media/flow.mp4)

Add a buyer (the register fills in the details from the NIP), write the invoice, confirm, issue, mark it paid, check the
reports. Click the animation for the sharper **[MP4 version](docs/media/flow.mp4)**. A 90-second tour with a Polish voice-over: **[demo-pl.mp4](docs/media/demo-pl.mp4)**.

| | |
|---|---|
| **Buyer details from the register** | **A draft with totals from the SDK** |
| ![Buyer lookup](docs/screenshots/35-contractor-lookup.png) | ![Draft](docs/screenshots/36-invoice-draft.png) |
| **Issuing asks first** | **The issued invoice** |
| ![Confirm](docs/screenshots/37-confirm-dialog.png) | ![Issued](docs/screenshots/38-invoice-issued.png) |
| **Reports, with costs** | **Dashboard afterwards** |
| ![Reports](docs/screenshots/39-reports.png) | ![Dashboard](docs/screenshots/40-dashboard.png) |

## What it will do

- **Connect** a company to KSeF with a token, a certificate or a signature made outside the app (trusted profile: the
  app prepares the login document, you sign it, the app keeps the login for as long as KSeF allows), and check the
  connection before anything is sent.
- **Issue** invoices (VAT, corrections, advance and settlement invoices), with contractors, products and numbering
  series; send them, follow their status, keep the UPO and print the QR code.
- **Receive** purchase invoices by synchronising from KSeF, browse and search them, download XML and PDF.
- **Stay safe when KSeF is down**: a banner while KSeF is down (production), offline invoices with their two QR codes,
  the delivery deadline counted in Polish business days, a total-failure mode without QR codes, and a reminder
  (in the app and by a daily e-mail) until they are delivered.
- **Print** any issued or received invoice as a PDF, in Polish or English, with the KSeF QR codes; design your own
  templates (layout, colour, font, logo, what is shown) in an editor with a live preview.
- **Polish VAT details**: split payment (MPP), cash accounting, VAT exemption basis, GTU codes.
- **Accountant access**: a read-only account that can look at the books and download documents.
- **Several companies** in one installation, switched from the top bar.
- **Suppliers**: due dates of purchase invoices, "mark as paid", and what you still owe on the dashboard.
- **Bank statement import**: upload the CSV from your bank and confirm the suggested payments.
- **For your accountant**: a read-only account, the sales register as CSV and a ZIP of the period (registers, XML, PDF).
- **API and webhooks**: `/api/v1` with per-company tokens (read, or read and create drafts) and signed webhooks (Integrations page).
- **Audit log** of what happened to the books and settings, with who and when.
- **Advance and final invoices** (ZAL/ROZ), with the final one showing only what remains to pay.
- **Proforma** invoices that turn into VAT invoices in one click.
- **Correct** accepted invoices (KOR): the lines before and after, totals as the difference, a PDF that shows both.
- **Invoice in other currencies** (EUR, USD, ...) with the NBP rate fetched for you and the VAT converted to PLN.
- **E-mail** an invoice to the buyer as a PDF in one click.
- **Repeat** invoices weekly, monthly, quarterly or yearly, as drafts or issued automatically.
- **Payment reminders**: one click on a late invoice, or automatic (off unless you turn it on).
- **Follow the money**: payments per invoice, paid / partly paid / overdue, receivables ageing.
- **Report**: sales by month, VAT by rate, top customers, and the sales register as a CSV file for your accountant.
- **Import** contractors and products from a CSV file (the format Excel saves).
- **Run anywhere**: in a browser (Docker, a server, a NAS) first; as a desktop app for Windows and macOS from the same code.

Works for one company or for several in the same installation (a switcher in the top bar): handy for an accountant.

## Stack

Laravel 13, Inertia with React and TypeScript, Tailwind, PHP 8.3+, SQLite by default (PostgreSQL optional), the KSeF SDK used directly.
Why this and not something else: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Try it

```bash
composer install && npm ci
cp .env.example .env && php artisan key:generate
php artisan migrate
npm run build
php artisan serve        # http://localhost:8000
php artisan queue:work   # sends and receives invoices in the background (`composer run dev` starts it for you)
php artisan schedule:work   # fetches new purchase invoices, checks KSeF's availability and sends the daily e-mail (or run `schedule:run` from cron)
```

To look around with example data (local use only; the login is `demo@example.test` / `demo-password-123`):

```bash
php artisan db:seed --class=DemoSeeder
```

Start on the KSeF **TEST** environment: it needs no real credentials and nothing you do there is real.

## Security

The app stores KSeF tokens and certificates. They are encrypted in the database with the application key
(`APP_KEY`: back it up, and never commit it), never written to logs, and never shown again after saving.
Run it behind HTTPS and keep the installation private to the people who work with your invoices.

## Disclaimer

This is a tool, not tax or accounting advice. Check invoices and the rules that apply to you with your accountant.

## License

MIT, see [LICENSE](LICENSE).
