# Free SMM panel script (PHP, MIT license)

A small SMM panel that you can run, change and use for business. Your customers load a balance and order, the script buys from your provider through the standard API v2, and refunds for partial and canceled orders happen by themselves.

Plain PHP and one SQLite file. No framework, no Composer packages, no license key, no encoded files.

![Price list of the panel](docs/services.png)

## Try it in one minute

You need PHP 8.1 or newer with the usual `curl` and `pdo_sqlite` extensions.

```bash
git clone https://github.com/rootsmm/smm-panel-script
cd smm-panel-script
cp config.sample.php config.php     # open it and write an admin_password
php cron.php                        # imports the services
php -S localhost:8000 -t public
```

Open `http://localhost:8000`, sign up, then add money to your own account at `http://localhost:8000/admin`.

The sample settings use a free [practice server](https://github.com/rootsmm/smm-panel-api#try-it-in-ten-seconds). It answers like a real panel and orders nothing: service 1 completes after two minutes, service 3 always ends as Partial, service 4 is always canceled and service 5 is always refused. Run `php cron.php` again after a while and watch the refunds arrive.

## What it does

| Part | How it works |
|---|---|
| Services | Imported from your provider every 6 hours, sold at cost times your markup |
| Orders | The money is taken first, then the provider is asked. A refused order is paid back at once |
| Status | Every 5 minutes for all open orders, 100 in one request |
| Partial and Canceled | The missing part returns to the balance once, even if two jobs run at the same time |
| No answer from the provider | The order is never sent twice. It waits on the admin page until you have looked it up |
| Admin | Add money, search customers, import services, settle unclear orders. Optional code from an authenticator app |
| API v2 | Your resellers connect their own panel or program with a key |
| Backup | One copy of the database for each day of the week |

## What it does not do

- **No payment gateway.** You add money by hand on the admin page. If you connect a gateway, call `credit()` only from its signed notification, never from the page the customer returns to.
- **Only services that are ordered by quantity.** Custom comments, packages and subscriptions are skipped during the import.
- **One provider,** with prices in US dollars.
- **No email.** There is no "forgot password" page.
- SQLite is fine for a new panel. Move to a database server before you have many orders every second.

## Put it on your hosting

1. Upload the folder **next to** `public_html`, not into it.
2. Point the domain at `smm-panel-script/public`. In cPanel: Domains, Manage, New Document Root.
3. Copy `config.sample.php` to `config.php`. Write the name, an `admin_password` of at least 12 characters, your markup and the payment note.
4. Add a cron job for every 5 minutes: `php /home/YOU/smm-panel-script/cron.php`
5. Switch on HTTPS.
6. Optional: `php cron.php totp` prints a secret for your authenticator app.

If you cannot change the document root, upload the folder into `public_html` and use `your-domain.com/smm-panel-script/public/`. On Apache and LiteSpeed the included `.htaccess` closes everything else. Check it: `your-domain.com/smm-panel-script/schema.sql` has to answer "Forbidden". On Nginx, use the `public` folder as `root` and add `try_files $uri /index.php$is_args$args;`.

## Connect a provider

Any panel with API v2 works. Put its API address into `provider_url` and your key into `provider_key`, then run `php cron.php`. Place one small order and see whether it ends as Completed before you open the panel to customers.

We make this script at [RootSMM](https://rootsmm.com), an [SMM provider](https://rootsmm.com/smm-provider) for panel owners, and we are happy if you connect us. Nothing in the code depends on it.

## How the money is protected

- Amounts are whole numbers, in millionths of a dollar.
- The database itself refuses a balance below zero, so simultaneous orders cannot spend the same money.
- Every change of a balance writes a line in the ledger, in the same transaction.
- `php tests/run.php` checks this with a pretend provider: eight orders at the same moment with money for one, six refund jobs at the same moment, refused orders and lost answers.

## Questions

**May I use it for a business?** Yes. The MIT license allows commercial use, changes and resale. Keep the copyright line in `LICENSE`.

**Is a free script safe?** Read it: the whole panel is about 500 lines. Never install a "nulled" copy of a paid script. It has no updates, and nobody knows what was added to it.

**What else does a panel need?** A domain, hosting, a way to take payments and time for support. Our guide has the [real costs of starting an SMM panel](https://rootsmm.com/start-smm-panel).

**Is it allowed?** Social networks forbid bought engagement in their terms and can remove it. The law differs by country and by use. Tell your customers.

## License

[MIT](LICENSE). Found a bug? Open an issue. Found a security problem? Write to support@rootsmm.com instead.
