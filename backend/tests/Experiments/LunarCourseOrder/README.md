# Kashier settlement on a Lunar course order

Run this experiment on disposable local MySQL with the backend's PHP dependencies and Python 3. The source schema must contain the ROKN and Lunar migrations. The schema command reads definitions and creates a new database. It copies no rows. The runtime database is never selected by default.

```powershell
php schema.php lunar_trial lunar_order_trial_1 34349
$env:ROKN_TRIAL_DATABASE = 'lunar_order_trial_1'
$env:ROKN_TRIAL_ENV = 'path/to/local-lab.env'
python run-trial.py
```

Run from this directory. Supply MySQL credentials for schema creation through MYSQL_USER and MYSQL_PWD. Give the local Laravel database account access to the new database before running the scenarios. The env file must point to the local MySQL instance.

The course quote supplies prices in piastres to a Lunar order and its digital line. The course tier has a foreign key on the order. The legacy order model reads the same row through a MySQL view so checkout, invoices and enrolment use the native ID. An accepted payment records a Lunar capture inside the existing settlement transaction.

The fixture drives the course checkout service, signs local return and webhook messages and replaces Kashier's network response. It runs both arrival orders against two PHP workers. A listener pauses the first worker after it takes the application's learner lock. The second worker must contend on that lock. The assertions read wallet movements, native captures, invoices and enrolment writes after both deliveries and after replay.

The view is scoped to this experiment. Production adoption requires migrating the other order writers that supply major-unit amounts, including non-Kashier orders, and verifying reversal and reporting paths. The trial uses ROKN's existing course quote directly and does not introduce a Lunar cart or a second catalogue.

