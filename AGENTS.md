# commerce_turmite

Drupal Commerce payment gateway for Turmite, a self-hosted crypto payment
gateway. Public repository, GPL-2.0-or-later, as drupal.org requires.

- `src/Plugin/Commerce/PaymentGateway/Turmite.php`: settings, the return page
  and the IPN endpoint.
- `src/PluginForm/TurmiteOffsiteForm.php`: creates the invoice and redirects.
- `src/PaymentRecorder.php`: all rules for what an IPN changes.
- `commerce_turmite.workflows.yml`: the states of a payment.
- Only an IPN completes a payment. Commerce marks a placed order "Completed"
  with its default workflow, also when it is unpaid, so the return page must not
  place an order.
- `tests/fixtures/signatures.json` comes from the signing code of the Turmite
  server.

## Test

- `tools/test CORE COMMERCE [FOLDER]` installs Drupal in a folder and runs
  phpcs, phpstan and phpunit, as the drupal.org pipeline does. Run it for
  `'^10.6' '^3'`, `'^11' '^3'` and `'^12' '^4@alpha'`.
- After a change of the checkout or the IPN, pay an order in a real shop against
  a Turmite server in demo mode: paid, half paid and then the rest, refunded,
  wrong signature, wrong amount, the same IPN two times.

## Release

1. Tag `main` with `v1.0.0` and push the tag. CI attaches the zip to a GitHub
   release.
2. Push the same commit to branch `1.0.x` of
   `git.drupalcode.org/project/commerce_turmite`, tag it `1.0.0`, and add the
   release on drupal.org.

`.gitattributes` keeps the files for GitHub and for agents out of the zip.
