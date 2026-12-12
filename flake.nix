{
  description = "cohete-mcp - declare a use case once, expose it as console command, MCP tool and HTTP endpoint";

  inputs = {
    nixpkgs.url = "github:NixOS/nixpkgs/nixos-unstable";
  };

  outputs = { self, nixpkgs }:
    let
      systems = [ "x86_64-linux" "aarch64-linux" "aarch64-darwin" ];
      forAllSystems = nixpkgs.lib.genAttrs systems;
      pkgsFor = system: import nixpkgs { inherit system; };

      # The PHP matrix. The LAST one is the newest: it is what `nix develop` and `nix run .#test` use.
      phpAttrs = [ "php82" "php83" "php84" "php85" ];
      newest = "php85";

      phpEnv = pkgs: attr: pkgs.${attr}.buildEnv {
        extensions = { enabled, all }: enabled ++ (with all; [ pcntl posix sockets ]);
        extraConfig = ''
          memory_limit = 512M
        '';
      };

      # composer.lock pins the dependencies; they are downloaded once, in a fixed-output derivation
      # (the only step with network), and every PHP version of the matrix tests against the same vendor/.
      # After changing composer.lock: set vendorHash to lib.fakeHash, run `nix flake check`, paste the hash it prints.
      vendorHash = "sha256-k4XyutSCRMe2mcpCSSfhurjQVql0h2h5RPgtuJfW/wI=";

      vendorFor = pkgs:
        let php = phpEnv pkgs newest;
        in pkgs.stdenvNoCC.mkDerivation {
          name = "cohete-mcp-vendor";
          src = builtins.path { path = ./.; name = "manifest"; filter = p: _: baseNameOf p == "composer.json" || baseNameOf p == "composer.lock"; };
          nativeBuildInputs = [ php php.packages.composer pkgs.cacert ];
          SSL_CERT_FILE = "${pkgs.cacert}/etc/ssl/certs/ca-bundle.crt";
          buildPhase = ''
            export HOME=$TMPDIR COMPOSER_HOME=$TMPDIR/composer
            composer install --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
          '';
          installPhase = "cp -r vendor $out";
          outputHashMode = "recursive";
          outputHashAlgo = "sha256";
          outputHash = vendorHash;
        };

      # Runs phpunit (+ phpstan) with the given PHP over the shared vendor/.
      testsFor = pkgs: attr:
        let php = phpEnv pkgs attr;
        in pkgs.runCommand "cohete-mcp-tests-${attr}" {
          nativeBuildInputs = [ php php.packages.composer ];
        } ''
          cp -r ${self} source && chmod -R u+w source && cd source
          cp -r ${vendorFor pkgs} vendor && chmod -R u+w vendor
          export HOME=$TMPDIR COMPOSER_HOME=$TMPDIR/composer
          composer dump-autoload --no-interaction
          php -v | head -1
          php vendor/bin/phpunit --no-coverage
          php vendor/bin/phpstan analyse --no-progress
          touch $out
        '';

      # `nix run .#test[-phpNN] [-- phpunit args]` in the working tree (installs vendor/ if missing).
      runner = pkgs: attr: name: cmd:
        let php = phpEnv pkgs attr;
        in pkgs.writeShellScriptBin name ''
          set -euo pipefail
          export PATH=${pkgs.lib.makeBinPath [ php php.packages.composer pkgs.git ]}:$PATH
          export COMPOSER_HOME="''${COMPOSER_HOME:-$PWD/.composer-home}"
          if [ ! -f vendor/autoload.php ]; then
            composer install --no-interaction --no-progress
          fi
          php -v | head -1
          ${cmd}
        '';
    in
    {
      devShells = forAllSystems (system:
        let
          pkgs = pkgsFor system;
          # The browser tests of <cohete-commands> (tests/Browser, `make ui-test`): Playwright for Python with the browsers
          # of the store. NOT in `nix flake check`: there is no Chromium in the sandbox.
          python = pkgs.python3.withPackages (p: [ p.playwright p.pytest ]);
          shell = attr:
            let php = phpEnv pkgs attr;
            in pkgs.mkShell {
              buildInputs = [ php php.packages.composer python pkgs.gnumake ];
              PLAYWRIGHT_BROWSERS_PATH = "${pkgs.playwright-driver.browsers.override { withFirefox = false; withWebkit = false; }}";
              PLAYWRIGHT_SKIP_VALIDATE_HOST_REQUIREMENTS = "true";
              shellHook = ''
                echo "cohete-mcp dev environment (PHP $(php -r 'echo PHP_VERSION;'))"
                echo "  composer install"
                echo "  nix run .#test        phpunit        (nix run .#test-php83 ... per version)"
                echo "  nix run .#analyse     phpstan"
                echo "  nix flake check       the whole matrix: ${builtins.concatStringsSep ", " phpAttrs}"
                echo "  make ui-test          the browser tests of <cohete-commands> (Playwright, Chromium; not in flake check)"
              '';
            };
        in
        { default = shell newest; } // nixpkgs.lib.genAttrs phpAttrs shell);

      apps = forAllSystems (system:
        let
          pkgs = pkgsFor system;
          app = attr: name: cmd: { type = "app"; program = "${runner pkgs attr name cmd}/bin/${name}"; };
          perVersion = nixpkgs.lib.listToAttrs (map (attr: {
            name = "test-${attr}";
            value = app attr "cohete-mcp-test-${attr}" ''exec vendor/bin/phpunit "$@"'';
          }) phpAttrs);
        in
        {
          test = app newest "cohete-mcp-test" ''exec vendor/bin/phpunit "$@"'';
          analyse = app newest "cohete-mcp-analyse" ''exec vendor/bin/phpstan analyse --no-progress "$@"'';
        } // perVersion);

      # `nix flake check`: one check per PHP version.
      checks = forAllSystems (system:
        let pkgs = pkgsFor system;
        in nixpkgs.lib.genAttrs (map (a: "tests-${a}") phpAttrs) (name: testsFor pkgs (nixpkgs.lib.removePrefix "tests-" name)));
    };
}
