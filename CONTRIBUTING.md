# Contributing to Network Maps

Branch from `master` and use a branch name without a slash, such as `map-cut-simulation`. Keep commits small and give each an imperative subject under about 60 characters.

## Develop locally

From an ISPGrid checkout with its development dependencies installed, point Composer at the add-on checkout. Replace `/path/to/ispgrid-network-maps` with its actual path.

```sh
composer config repositories.network-maps path /path/to/ispgrid-network-maps
composer require ispgrid/network-maps:@dev
php vendor/bin/pest --test-directory=vendor/ispgrid/network-maps/tests vendor/ispgrid/network-maps/tests
php vendor/bin/pint --test vendor/ispgrid/network-maps/src vendor/ispgrid/network-maps/tests
node --test vendor/ispgrid/network-maps/tests/js/networks.test.mjs
```

Keep the host checkout's temporary Composer changes out of commits.

## Open a pull request

Describe what changed, why, and how you verified it. Link the related issue when there is one. Include a screenshot for visible changes and use synthetic network and customer data in it.
