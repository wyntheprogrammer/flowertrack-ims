# FlowerTrack local presentation

Use the [Windows and XAMPP setup guide](https://github.com/wyntheprogrammer/flowertrack-ims-docs/blob/main/docs/SETUP_GUIDE.md) for installation, dependency checks, backups, recovery and upgrades. Use the application’s `main` branch.

## First run on an empty local database

After installing dependencies, creating the local .env and key, building assets, linking storage and configuring Python, check that the target is the empty local `flowertrack_ims` database.

```powershell
php artisan migrate --seed
php artisan db:seed --class=StemImageSeeder
php artisan spoilage:train
php artisan db:seed --class=FlowerTrackForecastSeeder
php artisan serve
```

On later visits start MariaDB and run only `php artisan serve`. Never use migrate:fresh to update a working installation. It drops every table.

## Walkthrough

1. Sign in at /login using doom@gmail.com, stark@gmail.com or parker@gmail.com. For the storefront use /shop/sign-in with potts@gmail.com. Fresh local demo password is `123`. Keep these identities offline and mail on the log driver.
2. Compare the Dashboard’s Stems and Bouquets charts. Verify 25 stems and 195 bouquets in Flower Management. The seed creates one batch per product per month beginning January 2026.
3. Record a spoilage stock-out on an available batch. A finished bouquet affects physical bouquet stock only. The batch’s stems-per-bouquet value converts its exposure for the linked stem model.
4. Open Spoilage Prediction and leave the tab open until the check finishes. Eligible same-day ledger drafts participate. Unchanged stems can be skipped. The forecast starts tomorrow in Manila. Compare the four time windows and seven-day risk. Rounded quantities are estimates, never stock deductions.
5. Review sales in Reports. Earlier presentation sales can show the renamed client while the stored transaction and audit history stay intact.

Generated presentation history demonstrates workflows. It does not establish real-world forecasting accuracy.
