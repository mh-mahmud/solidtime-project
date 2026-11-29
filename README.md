Envobyte Assignment — Setup Log
Environment
OS: Ubuntu (ThinkPad T580), Docker + Docker Compose

Stack: Laravel Sail (PHP 8.3), PostgreSQL 15, MinIO, Mailpit, Gotenberg

Base commit: ec74a1d841c7c0016aa20391ff02ea97560adb1d

Steps taken
Cloned the repository, checked out branch envobyte-assignment at the base commit, and pushed to a private GitHub repository. Invited wadud.envbyte@gmail.com as collaborator.

Copied .env.example to .env.

Created the external Docker network required by the compose file:
docker network create reverse-proxy-docker-traefik_routing

Installed PHP dependencies without PHP on the host:

docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/var/www/html" -w /var/www/html \
  laravelsail/php83-composer:latest composer install --ignore-platform-reqs
  
 Started Sail: ./vendor/bin/sail up -d

Generated the application key: ./vendor/bin/sail artisan key:generate

Ran migrations: ./vendor/bin/sail artisan migrate

Ran the smoke test: ./vendor/bin/sail artisan test --filter=TimeEntryEndpointTest

Problems faced and how they were resolved
1. MinIO images no longer available on Docker Hub
Symptom: ./vendor/bin/sail up -d failed with:


Error response from daemon: pull access denied for minio/mc, repository does not exist or may require 'docker login'
Error response from daemon: No such image: minio/minio:latest

Cause: The minio/minio and minio/mc repositories were removed from Docker Hub (404). This is an upstream change, not a project misconfiguration.

Attempted fix: Switched both images to the quay.io/minio/* mirror, as suggested by community reports.

401 UNAUTHORIZED ... HEAD request to https://quay.io/v2/minio/minio/manifests/latest

Cause: quay.io also stopped allowing anonymous pulls of MinIO images.

Final resolution: Switched to the community-maintained fork pgsty/minio (a direct fork of MinIO's older code with the same CLI and environment-variable behavior), used for both the minio and minio-create-bucket services. The image ships with the mc client, so the existing healthcheck (mc ready local) and create_bucket.sh entrypoint continued to work without modification.

Note: This is an environment-level change only. No application code was touched for this.


2. All API tests failing with LogicException: Invalid key supplied
Symptom: Running ./vendor/bin/sail artisan test --filter=UserTimeEntryEndpointTest produced 205 failures, all rooted in:
LogicException
Invalid key supplied
at vendor/league/oauth2-server/src/CryptKey.php:77


Cause: solidtime uses Laravel Passport for API authentication. The Passport RSA key pair (storage/oauth-private.key, storage/oauth-public.key) was missing on a fresh clone. The assignment's setup steps include artisan key:generate (which only creates APP_KEY), but not Passport key generation.

Resolution: Generated the Passport keys:
./vendor/bin/sail artisan passport:install

Then cleared config cache and re-ran the tests:
./vendor/bin/sail artisan config:clear
./vendor/bin/sail artisan test --filter=UserTimeEntryEndpointTest

Outcome: The authentication-related failures disappeared once the keys existed and were readable by the Sail container.
Any remaining pre-existing failures on the base commit are noted separately below.

FAILED  Tests\Unit\Endpoint\Api\V1\UserTimeEntryEndpointTest > my active endpoint returns not found if user has no active time entry                                LogicException   
  Invalid key supplied

  at vendor/league/oauth2-server/src/CryptKey.php:77
     73▕             if (!$this->isValidKey($this->keyContents, $this->passPhrase ?? '')) {
     74▕                 throw new LogicException('Unable to read key from file ' . $keyPath);
     75▕             }
     76▕         } else {
  ➜  77▕             throw new LogicException('Invalid key supplied');
     78▕         }
     79▕ 
     80▕         if ($keyPermissionsCheck === true && PHP_OS_FAMILY !== 'Windows') {
     81▕             // Verify the permissions of the key

      +15 vendor frames 
  16  tests/Unit/Endpoint/Api/V1/UserTimeEntryEndpointTest.php:71


  Tests:    205 failed (3 assertions)
  Duration: 18.61s
  
  
 Solution (execute in order)
Step 1: Generate Passport keys

bash
./vendor/bin/sail artisan passport:install











fox@fox-ThinkPad-T580:~/phpapp/solidtime$ ./vendor/bin/sail artisan test --filter=RecalculateBillableRatesJobTest

   PASS  Tests\Unit\Jobs\RecalculateBillableRatesJobTest
  ✓ job recomputes rate from current db state not payload                                                                                                                        1.66s  
  ✓ out of order jobs converge to current rate                                                                                                                                   0.13s  
  ✓ duplicate job is idempotent                                                                                                                                                  0.10s  
  ✓ ten dispatches in one minute create one unique job                                                                                                                           0.06s  

  Tests:    4 passed (4 assertions)
  Duration: 2.55s
