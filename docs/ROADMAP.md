# Roadmap

Milestones are small enough to ship one by one. Each ends with something that works end to end on the KSeF TEST environment.

## M1: Connect a company
- [x] Skeleton (Laravel, Inertia + React, the SDK), CI
- [x] Companies with encrypted credentials; token store; KSeF gateway
- [x] Sign in; first-run setup of the administrator
- [x] Onboarding: environment, NIP, token or certificate (a signature made outside the app is stored as a choice; the signing screen is still to do)
- [x] Connection check (what `ksef-doctor` does), shown in the UI
- [x] Signing screen: for companies without a token or a certificate, the login is signed outside the app (qualified signature, trusted profile) and kept as long as KSeF allows

## M2: Issue invoices
- [x] Contractors
- [x] Products, numbering series (a number is never handed out twice)
- [x] Invoice draft: lines, VAT rates, live totals from the SDK, checks in words before sending
- [x] Issue: the number from the series, the FA(3) built and schema-validated by the SDK, both frozen; XML download
- [x] Corrections (KOR) of accepted invoices, before and after lines, several in a row (a EUR invoice and its correction accepted by KSeF TEST)
- [x] Advance and settlement invoices
- [x] Send in the background (queue), follow the status, keep the UPO and the KSeF number; safe to send again after a lost connection
- [x] Invoice view with the QR code; download the XML

## M3: Receive invoices
- [x] Synchronisation of purchase invoices: the first one from a date you choose, then every 15 minutes, incremental
- [x] List with search and filters, "new" markers; invoice page built on the SDK reader; download XML

## M4: Stay safe
- [x] Availability banner (production only: the TEST availability service shows made-up failures)
- [x] Offline invoices: the Offline certificate, QR codes I and II, the delivery deadline, a reminder on the dashboard, delivery with one click
- [x] Error handling in the UI: rejected invoices explained, retries without duplicates
- [x] Audit log (issuing, sending, KSeF verdicts, payments, deletions, e-mails, settings, backups); backup download

## M5: PDF and polish
- [x] PDF of issued and received invoices (Polish or English, with the KSeF QR codes)
- [x] Total failure: issuing outside KSeF without QR codes and certificate (check the delivery rules with the Ministry's announcement)
- [x] E-mail summary (offline deadlines, new purchases, rejections; MAIL_* in the environment)
- [x] UPO as a readable PDF (the signed XML stays the official document; parsed from a real UPO of KSeF TEST)
- [x] Polish and English interface (more languages: add a JSON file)
- [x] Import contractors and products from CSV (Polish or English headers, UTF-8 or Windows-1250)

## M5b: Make it a product (autonomous session)
- [x] Invoice templates: editor with live PDF preview, three layouts, colour, font, logo, visible parts, saved templates, per-invoice choice

- [x] Payments: register of payments, paid / partly paid / overdue, one-click "paid", invoice list filters and search
- [x] Dashboard and reports: sales by month, VAT by rate, top customers, receivables ageing, sales register CSV

- [x] Recurring invoices: weekly to yearly, draft or issued automatically, daily scheduler run

- [x] Invoice by e-mail: PDF attached, message editable, remembered on the invoice
- [x] Invoice defaults (payment term, method, bank account, notes)

- [x] Contractor data by NIP from the Ministry of Finance VAT register (white list); VAT status shown. Unverified against the live API from the build sandbox (the register blocks datacenter addresses): check on a real machine

- [x] Backup: one-click download of a consistent SQLite snapshot (restore: put the file back as the database)

- [x] Foreign-currency invoices: currency, NBP rate of the last business day before the sale (fetched), VAT in PLN on the page and PDF
- [x] Foreign-currency sales in the report show the VAT in PLN

- [x] Proforma invoices: own numbering, PDF and e-mail, never sent to KSeF, one click to make the VAT invoice from it
- [x] Advance (ZAL) and final (ROZ) invoices: tax taken out of the payment, the advance recorded as paid, the final invoice shows what remains (both accepted by KSeF TEST)

- [x] Polish VAT remarks: split payment (MPP), cash accounting, basis for the VAT exemption, GTU group per line

- [x] Mail server settings in the app (encrypted), used for invoices and summaries; MAIL_* stays the fallback

- [x] Contractor list shows how many invoices each buyer has and what they still owe

- [x] Quick search (⌘K / Ctrl+K) across invoices, purchases, contractors and products

- [x] Bank statement (CSV) → payments: each incoming payment matched to an unpaid invoice (number in the title, amount, payer); a person confirms; never pays more than is left

- [x] Payables: due date of purchase invoices, "mark as paid", unpaid filter, what you owe suppliers on the dashboard

- [x] Several companies in one installation: a switcher in the top bar, add a company, each with its own data, logins, templates and settings

- [x] Users and an accountant role: look at the books and download documents, nothing else (allow-list of routes); owners manage accounts

- [x] The invoice list filters, searches and pages in the database (30 per page), with live counts on the tabs

## M6: Desktop
- [x] CI builds unsigned installers for Windows and macOS (see docs/DESKTOP.md)
- [x] The desktop app starts its own queue worker and scheduler (NativePHP child processes; written from the package API, not yet run in a real installer)
- [ ] Manual check that the installers start and work on real Windows and macOS machines
- [ ] Packaging, signing and notarisation, auto-update

- [x] A product remembers its GTU code; picking it fills the invoice line (CSV import understands a GTU column)
- [x] One-click ZIP for the accountant: sales and purchase registers (with KSeF numbers), the invoices as XML and PDF
- [x] "Remind about payment" on a late invoice: a ready e-mail with the amount, the due date and the account, PDF attached
- [x] "Copy link to the PDF": a signed link (30 days) the buyer opens without an account
- [x] Cost categories on purchase invoices (free text with suggestions), a filter on the list, "Costs by category" in the reports and a column in the accountant package
- [x] Optional automatic payment reminders (off by default): N days after the due date, then weekly, at most three, only to buyers with an e-mail
- [x] A confirmation dialog of the app's own replaces the browser's confirm() everywhere
- [x] Company page: "Fetch" fills the seller's name and address from the MF register; a hint on where the KSeF token comes from (shared lookup hook with contractors)
- [x] The first "New invoice" creates a default numbering series (FV/001/2026), so the first invoice needs no setup; clearer message when the buyer is missing
- [x] An invoice line remembers the catalogue product it came from (kept in copies, corrections and duplicates; a foreign product is never linked); "Top products" in the reports, with the net as the SDK rounds it

## M7: Integrations
- [x] Read-only REST API (`/api/v1`: invoices, PDF, contractors, products, purchases) with per-company bearer tokens (stored as hashes, shown once)
- [x] Signed webhooks (HMAC-SHA256) for accepted/rejected invoices, payments and new purchases; https to public addresses only, retried with back-off
- [x] `POST /api/v1/invoices` creates a draft (never issues or sends) with a token that was made with that permission; the buyer is found by NIP or made

## Later
Nothing planned yet.
