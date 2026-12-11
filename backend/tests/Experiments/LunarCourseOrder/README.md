# Concurrent settlement of a course payment

Use a dedicated local MySQL database named lunar_order_trial_NUMBER with the current backend migrations applied. Set ROKN_TRIAL_DATABASE to its name and ROKN_TRIAL_ENV to the Laravel environment file for the loopback MySQL instance. From this directory run python run-trial.py.

The fixture calls the application's course checkout and settlement services. Only the provider HTTP response is simulated. Two local PHP workers send signed return and webhook deliveries in both arrival orders. A query listener pauses the first worker after it takes the learner lock so that the second worker must wait on the same lock. Assertions read the native order, line, capture, wallet debit, invoice and enrolment before settlement and after replay.
