# Dev tests

Not in the plugin zip. **Both wipe all inventory data**, so only run them on a
throwaway local WordPress. `volunteer-signup/dev-tests/README.md` has the steps
to set one up. Then link this folder into `wp-content/plugins/`, copy
`square-mock.php` to `wp-content/mu-plugins/`, turn on pretty links
(`wp option update permalink_structure '/%postname%/'`) and run
`PHP_CLI_SERVER_WORKERS=4 php -S localhost:8090 -t <site>`.

| File | How | Checks |
| --- | --- | --- |
| `test-flow.php` | `wp eval-file dev-tests/test-flow.php` | The numbers: ties, returns, late sales, outages, location changes, undo, email |
| `e2e.test.js` | `WP="wp --allow-root --path=<site>" node dev-tests/e2e.test.js http://localhost:8090` | The page on a phone, access, settings. Screenshots go to `$SHOTS` (default `/tmp/cinv-shots`) |
| `square-mock.php` | must-use plugin | Fake Square and a mail catcher |
