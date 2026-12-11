# Native course contract

`course-wire.openapi.json` describes the course response structure consumed by
the mobile decoders. It is not a complete API specification. Scalar values stay
unknown until the existing runtime decoders validate them.

After changing this boundary, run `npm run api:generate` in `mobile`.
`npm run api:check` verifies the generated types without changing files.
