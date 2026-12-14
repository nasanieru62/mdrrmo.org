# Municipal Bayanihan

A community assistance and donation portal for the Municipal Disaster Risk Reduction and Management Office of Polomolok, South Cotabato. It uses PHP, PDO, MariaDB or MySQL, HTML, CSS, and vanilla JavaScript.

## Run on XAMPP

1. Install PHP 8.2 or later with PDO MySQL, mbstring, and fileinfo. Use MariaDB 10.4 or later or MySQL 8.0.16 or later. Start Apache and the database in XAMPP.
2. Extract the `municipal-bayanihan` folder into `htdocs`. Enable Apache `mod_rewrite` and allow the included `.htaccess` rules for that folder.
3. Import `sql/mdrrmodb.sql` using phpMyAdmin or the MySQL command line. **This is a clean installation script. Re-importing drops the app tables and their data.** Back up any database in use before importing.
4. Copy `config/local.example.php` to `config/local.php` and set the database credentials and base URL. The XAMPP example opens at `http://localhost/municipal-bayanihan/public/` and stores private files in `municipal-bayanihan-private` beside `htdocs`. Set `storage` to a writable directory outside the web root.
5. In the project folder, create a staff account with `php bin/account.php create-admin YOUR_EMAIL FIRST_NAME LAST_NAME`. On Windows, use `C:\xampp\php\php.exe` if PHP is missing from your PATH. The command prints a randomly generated password once.
6. Open the base URL in a browser. For a deployment with its own Apache virtual host, set the document root to the project's `public/` directory and update the base URL.

For local testing you can keep `mail_mode` set to `log`. Open verification and reset links from the files in the `mail/` subfolder of your private storage directory. For deployment, configure PHP's mail transport and set `mail_mode` to `mail`, `mail_from` to your verified sender, and the base URL to the HTTPS URL. Give the Apache user write access to the private storage directory. Set PHP `upload_max_filesize=10M`, `post_max_size=210M`, and `max_file_uploads=20` in `php.ini` and restart Apache.

## Demo accounts

On a local testing database, run `php bin/account.php demo`. It creates **demo-only** admin, donor, and beneficiary accounts with unique email addresses and random passwords. The SQL import includes no sign-in credentials.

## Donation records

Use `gcash_details` and `bank_details` in `config/local.php` to display the municipality's verified transfer instructions. The app records cash donation references and proof for staff review.

Barangay distributions appear for active beneficiaries with a confirmed Polomolok address. Deleting campaigns and events archives them and preserves donation history.

## Database

The supplied brief referenced an export that was unavailable. This build uses the fresh schema authorized for the rebuild. The schema uses InnoDB and utf8mb4, computes names from their component fields, and enforces one target per donation.

## System ZIP download

Place the release archive at `public/Municipal-Bayanihan.zip` to show the download button on the Community feed. Keep the archive out of its own contents.
