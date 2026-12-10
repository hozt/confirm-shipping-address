# Confirm Shipping Address: scenario tests

WP-CLI scripts that check the plugin's flagging rules against a real WooCommerce install.
They create throwaway orders (no products, so no stock changes), capture all mail instead
of sending it, then delete the orders and restore any options or user data they touched.

Run from the site root (`app/public` on Local):

```sh
wp eval-file wp-content/plugins/confirm-shipping-address/tests/test-flagging.php
wp eval-file wp-content/plugins/confirm-shipping-address/tests/test-renewals.php
```

Each prints PASS/FAIL per check and a summary, and exits non-zero if anything failed.

- `test-flagging.php`: card, declined, pre-existing, local pickup, virtual, admin-created,
  wallet and bank-transfer orders; the "Confirm All Orders" setting on/off and its enable time.
- `test-renewals.php`: needs WooCommerce Subscriptions. Uses a real throwaway subscription to
  check renewals aren't flagged or emailed and don't roll back the customer's saved address.
  Temporarily changes the first administrator's saved shipping address, then restores it.

Safety: the scripts run only under WP-CLI and refuse unless `wp_get_environment_type()` is
`local`, `development` or `staging`. Don't deploy this folder to the live site.
