# Theme deployment

Both commands build production assets, then transfer theme files using the existing SSH account on port 65002. rsync is preferred; tar over SSH is the fallback. Neither command copies the database, uploads or wp-config.php. Remote files are not deleted, so removed source files require a separately reviewed cleanup.

## Staging

URL: https://stripe.echelonmotions.net/

WordPress root: `/home/u943866697/domains/echelonmotions.net/public_html/stripe`

Theme target: `/home/u943866697/domains/echelonmotions.net/public_html/stripe/wp-content/themes/car-rental-theme/`

```sh
npm run deploy:staging -- --dry-run
npm run deploy:staging
```

## Production

The existing production destination remains `/home/u943866697/domains/echelonmotions.net/public_html/wp-content/themes/car-rental-theme/`.

```sh
npm run deploy -- --dry-run
npm run deploy
```

Check the printed target before transferring. A dry run builds local assets and asks rsync to preview transfers without remote writes. With the tar fallback, dry run only validates the local archive; it does not verify remote access or compare files.

Git metadata, node_modules, payment SDK build dependencies, tests, local .env files and payment QA evidence are excluded. The bundled scoped SDK and built assets are included.

Back up the destination files and database before a release. Theme transfer alone does not configure Stripe, activate the theme, or set up scheduling. Follow `payment-operations.md` for staging test-mode configuration, the staging endpoint's own webhook signing secret, database migration checks, cache exclusions and the payment worker. Do not copy local sandbox booking records into staging or staging data into production.
