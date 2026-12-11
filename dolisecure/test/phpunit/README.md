
To run the phpunit tests, you must:

- Install phpunit (https://phpunit.de/)

- Set DOLIBARR_HTDOCS to the path of your Dolibarr htdocs directory, on an instance
  whose database is reachable (the bootstrap loads master.inc.php):

  export DOLIBARR_HTDOCS=/path/to/htdocs

- Deploy the module in that instance (symlink in htdocs/custom, the way the CI does):

  ln -sfn /path/to/dolibarr-community-modules/dolisecure /path/to/htdocs/custom/dolisecure

- Run phpunit:

  phpunit dolisecure/test/phpunit/DoliSecureCheckerTest.php

In CI the workflow `.github/workflows/module_dolisecure_phpunit.yml` does exactly that
on a fresh Dolibarr instance with its demo database.
