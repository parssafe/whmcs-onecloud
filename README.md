# OneCloud WHMCS Module for OneProvider

**1.0 Final** · [راهنمای فارسی](README.fa.md) · [Download ZIP](https://github.com/parssafe/whmcs-onecloud/archive/refs/heads/main.zip) · [Provider API](https://panel.op-net.com/api)

Sell OneProvider OneCloud virtual servers in WHMCS. Import plans and locations, assign orders to the right account and project, and give customers a Persian or English panel for traffic, reverse DNS and server recovery.

**ماژول وان‌کلاود برای WHMCS و مدیریت سرورهای OneProvider** | [نصب، تنظیمات و تصاویر پنل فارسی](README.fa.md)

![OneCloud WHMCS client area with resource cards and traffic chart](docs/screenshots/traffic.png)

## What you can do

- Organize general purpose, development, performance and storage plans into separate WHMCS groups or a single category.
- Share matching location options and OS templates. On eligible IPv6-only plans, review the optional IPv4 price separately from the base server price.
- Use the service panel to manage IPv4 PTR records, SSH keys, ISO mounting and boot order. Check provider events after a reinstall or power change.
- Offer online VNC where available. The PHP relay requires an outbound connection from the WHMCS host to the assigned console and concurrent PHP requests.

**Provider limits:** Changing a product in WHMCS does not automatically resize a OneCloud VM in this release. Confirm the provider-side resize and price before updating the service mapping. No OneCloud firewall editor is included.

## Install and configure

The distribution includes a WHMCS provisioning module, admin addon and automation hook. It does not require either of the other provider modules. Local tests used PHP 8.2 and 8.3 with cURL, OpenSSL and mbstring. Use HTTPS and a working WHMCS cron.

1. Back up your files and database. [Download the repository ZIP](https://github.com/parssafe/whmcs-onecloud/archive/refs/heads/main.zip) and extract it outside your web root.
2. From the extracted directory, merge only `modules/` and `includes/` into the WHMCS root. Keep existing files for other modules. Check the path names and case below.
3. In **Addon Modules**, activate **OneCloud** and grant access to the required admin roles. Open the addon and select **Accounts**.
4. Add your OneProvider API key and client key. Choose a default account and project for new orders. Keep a VM on its original account when you change the default.
5. In **Products**, import the catalog or map a test product. Review currency, markup, billing cycles, allowed images, locations and availability before publishing it.
6. Test one isolated order on staging. Verify that the WHMCS service maps to exactly one VM, check access from the correct client account, and review the operation report before enabling automation. Provider actions can incur charges.

| Component | Path in WHMCS |
| --- | --- |
| Admin addon | `modules/addons/OneCloud/` |
| Provisioning module | `modules/servers/OneCloud/` |
| Automation hook | `includes/hooks/OneCloudSync.php` |

## Panel screenshots

The screenshots use simulated data in the actual module UI. Available actions depend on the plan, account and administrator settings.

### Accounts and location synchronization

![OneCloud WHMCS admin addon: Accounts and location synchronization](docs/screenshots/admin.png)

### Reinstall an operating system

Select a family and version. **A reinstall erases the existing disk.** Confirm the target VM and back up its data first.

![OneCloud OS image selection in the Persian WHMCS client area](docs/screenshots/reinstall.png)

## Frequently asked questions

### Why does a new location not appear at checkout?

Refresh the catalog for the mapped account and project. Check that this plan is available in the location and that its location option is linked to the product. An account-wide location list is not proof of plan availability.

### Does a paid WHMCS invoice settle the provider bill?

No. WHMCS manages customer invoices and service dates. Provider billing is separate. Monitor provider credit and invoices independently. Check the WHMCS automation log and the provider state if a service remains suspended after payment.

### How should I report a problem?

Include the module version, PHP and WHMCS versions, steps to reproduce and a sanitized error code. Never post API keys, passwords, IP addresses, customer identifiers, private admin paths, console links or full logs. Report private issues through [Pars Safe](https://parssafe.com/).

Designed by **Mahdi Sedighi** · [Pars Safe](https://parssafe.com/). Keep third-party licenses and attribution notices with the bundled assets.
