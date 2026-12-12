# The browser tests of <cohete-commands>: inside `nix develop` (Playwright for Python and Chromium from the store).
# They start examples/serve.php on a free port themselves. Not part of `nix flake check` (no Chromium in the sandbox).
.PHONY: ui-test
ui-test:
	@test -f vendor/autoload.php || composer install --no-interaction --no-progress
	python -m pytest -q -p no:cacheprovider tests/Browser $(ARGS)
