{
  description = "cohete-usecase - declare a use case once, expose it as console command, MCP tool and HTTP endpoint";

  inputs = {
    nixpkgs.url = "github:NixOS/nixpkgs/nixos-unstable";
  };

  outputs = { self, nixpkgs }:
    let
      systems = [ "x86_64-linux" "aarch64-linux" "aarch64-darwin" ];
      forAllSystems = nixpkgs.lib.genAttrs systems;
      pkgsFor = system: import nixpkgs { inherit system; };

      phpFor = pkgs: pkgs.php82.buildEnv {
        extensions = { enabled, all }: enabled ++ (with all; [ pcntl posix sockets ]);
        extraConfig = ''
          memory_limit = 512M
        '';
      };
    in
    {
      devShells = forAllSystems (system:
        let
          pkgs = pkgsFor system;
          php = phpFor pkgs;
        in
        {
          default = pkgs.mkShell {
            buildInputs = [ php php.packages.composer ];
            shellHook = ''
              echo "cohete-usecase dev environment (PHP $(php -r 'echo PHP_VERSION;'))"
              echo "  composer install"
              echo "  nix run .#test        phpunit"
              echo "  nix run .#analyse     phpstan"
              echo "  php examples/bin/console --help"
            '';
          };
        });

      # nix run .#test [-- phpunit args]: installs dependencies if needed and runs phpunit.
      apps = forAllSystems (system:
        let
          pkgs = pkgsFor system;
          php = phpFor pkgs;
          script = name: cmd: pkgs.writeShellScriptBin name ''
            set -euo pipefail
            export PATH=${pkgs.lib.makeBinPath [ php php.packages.composer pkgs.git ]}:$PATH
            export COMPOSER_HOME="''${COMPOSER_HOME:-$PWD/.composer-home}"
            if [ ! -f vendor/autoload.php ]; then
              composer install --no-interaction --no-progress
            fi
            ${cmd}
          '';
        in
        {
          test = { type = "app"; program = "${script "cohete-usecase-test" ''exec vendor/bin/phpunit "$@"''}/bin/cohete-usecase-test"; };
          analyse = { type = "app"; program = "${script "cohete-usecase-analyse" ''exec vendor/bin/phpstan analyse --no-progress "$@"''}/bin/cohete-usecase-analyse"; };
        });

      checks = forAllSystems (system:
        let
          pkgs = pkgsFor system;
          php = phpFor pkgs;
        in
        {
          tests = pkgs.runCommand "cohete-usecase-tests" {
            src = self;
            nativeBuildInputs = [ php php.packages.composer pkgs.git ];
            COMPOSER_HOME = "/tmp/composer-home";
            COMPOSER_CACHE_DIR = "/tmp/composer-cache";
          } ''
            cp -r $src source && chmod -R u+w source && cd source
            export HOME=/tmp
            composer install --no-interaction --no-progress --prefer-dist
            vendor/bin/phpunit --no-coverage
            vendor/bin/phpstan analyse --no-progress
            touch $out
          '';
        });
    };
}
