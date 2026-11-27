# Trainer requests

The mobile client sends a question or submits a project only after the learner requests it. The privacy policy explains which providers process that input. The app has no sharing preference or preflight request.

Deploy the additive trainer-request migration and matching workers before the mobile update. The backend records the request mode on the submitted work so the worker can resume it after a restart. Older clients and previously queued work retain the legacy preference check. Authentication, enrollment and usage limits apply to both flows.
