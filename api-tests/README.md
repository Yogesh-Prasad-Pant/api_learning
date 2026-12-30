# API tests

Unzip into the project root. Needs PHP, `composer install` done, a `.env` with an app key, and Node 18+.

    node api-tests/run-tests.mjs

Each run rebuilds `database/postman.sqlite`, runs `DatabaseSeeder` then `ApiTestSeeder`, starts a server
on port 8765 and runs Newman. Results are saved to `api-tests/last-run.json` (contains tokens; ignored by git).

Not covered: rate limiting (429), the `99 Destructive` folder, and real eSewa/Khalti gateway responses.
`ApiTestSeeder` writes states directly into the database. It is for test databases only.
