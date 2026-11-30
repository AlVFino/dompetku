# Dompetku

Dompetku is a Laravel personal-finance app for recording income and expenses, managing categories and starting balance, reviewing transaction history, and viewing daily, weekly, monthly, and yearly reports.

## Run locally

1. Install PHP dependencies with `composer install`.
2. Configure the database in `.env` (`DB_CONNECTION`, database name, and credentials).
3. Run `php artisan migrate`.
4. Start Laravel with `php artisan serve`.
5. Open the local URL and register with your name, email, and password.

Registration creates the starter budget categories and their allocation percentages. At the start of each month, enter that month's opening budget from the dashboard; the amount is allocated across expense categories. Expenses require a category and are rejected if they exceed that category's remaining balance. Use the dashboard month selector to review a period; after a month ends, close it to move remaining category balances into the category marked as savings. New months have separate budgets and start at zero until an opening amount is entered. Percentage changes are saved in Categories and must total exactly 100%.

## Tests

Run the feature tests with `php artisan test`. The tests can run against SQLite in memory by setting `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:` in the test environment.
# dompetku
