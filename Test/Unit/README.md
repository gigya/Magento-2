Run the template regression suite after installing development dependencies:

```sh
vendor/bin/phpunit -c phpunit.xml.dist
```

The suite uses PHPUnit 9.6 and Magento's framework, customer and CSP classes. It renders templates with deterministic configuration and real CSP processors; it does not call the remote SDK. Generated factory classes are written to the system temporary directory.

When testing against a separate Magento dependency installation, set `MAGENTO_VENDOR_PATH` to its vendor directory and use a PHPUnit 9.6 executable. The default is the repository's `vendor` directory. The configuration selects the template suite; the older block tests can be run separately.
