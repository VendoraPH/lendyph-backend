#!/usr/bin/env bash
# backend/portfolio: this site's deploy, run on the VPS as root by the deploy gate's
# dispatcher (/usr/local/sbin/lendyph-deploy), always from the tip of the branch the
# site tracks, never from the commit that asked for it. Moved verbatim from
# .github/workflows/deploy-portfolio.yml (2026-11-30, separate deploy identities): the workflow now
# only asks the gate to run it, and this file is still the reviewed copy.
# The dispatcher sets EXPECTED_SHA and EXPECTED_REF (the workflow run's
# commit and ref), HOME=/root and a fixed PATH, as the SSH session did before.
set -e

DEPLOY_DIR=/var/www/lendyph-backend
DEPLOY_BRANCH=development

cd "$DEPLOY_DIR"
# Discard any local changes (e.g. regenerated api-docs.json) to avoid pull conflicts.
#
# This fetches one ref by name. That is why this directory had no
# refs/remotes/origin/development at all until now — it had only ever
# fetched `main`. The box's remote.origin.fetch is the default
# +refs/heads/*:refs/remotes/origin/*, so fetching `development` by name
# also creates and then maintains refs/remotes/origin/development, which
# the dispatch path of the assertion below needs in order to resolve a
# branch tip. It runs in this same ssh session, before that check.
git fetch origin development
# `checkout -f -B`, NOT `git reset --hard`. reset moves the commit but
# leaves HEAD on whatever branch it was already on — which here was a
# local branch literally named `main`. App\Services\DeploymentIdentity
# reads the branch straight out of .git/HEAD, so a reset would leave
# /api/health reporting branch "main" while serving development's code,
# and the branch assertion in the health step below would then fail on
# every single deploy. `-B` repoints HEAD at refs/heads/development and
# makes the move real. Idempotent whichever branch the directory was
# last left on.
git checkout -f -B development origin/development
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force
# Symlink public/storage -> storage/app/public so uploaded photos and
# valid-ID files are served at /storage/*. Idempotent; --force recreates a stale link.
php artisan storage:link --force
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan config:cache
php artisan route:cache
php artisan l5-swagger:generate
# Borrower photos and loan documents belong on the private disk, behind
# expiring signed links. This box was the one deployment where that
# migration had never run — because it is the only one with no deploy.sh,
# and the command lived in no deploy path at all. 60 identity documents
# were served anonymously at /storage/** until 2026-08-19. Idempotent:
# it skips anything already private, so the steady-state cost is nil.
php artisan files:move-private
chown -R www-data:www-data storage bootstrap/cache

# --- Did this deploy actually land? -----------------------------------------
# Nothing here used to assert the OUTCOME of a deploy. A green job proved that
# ssh connected and the deploy script exited 0 — not that the checkout moved.
# Every production verification this week was done by hand (reading /api/health,
# or `git rev-parse HEAD` over ssh) precisely because the job could not answer
# it: `Deploy Portfolio` failed with `dial tcp :22 i/o timeout` and its re-run
# failed the same way, four attempts across two runs; five other jobs failed on
# four occasions in one day and every one was fixed by a re-run with nothing
# changed; and a `Deploy binhs-coop` run was once dropped outright by a shared
# concurrency group, leaving the client's production frontend simply never
# updated. A box left on old code still returns HTTP 200 and still looks
# healthy from every angle except the deployed commit.
#
# Deliberately NOT an equality test against this run's commit. The deploy does
# `git fetch origin <branch>` + `git checkout -f -B <branch> origin/<branch>`, so it ships
# the branch tip AT THE MOMENT IT RUNS, not the commit that triggered this run;
# and the concurrency group queues deploys rather than cancelling them, so a
# queued older run can legitimately ship newer code. Ancestry is the honest
# assertion: HEAD must CONTAIN this run's commit, and is allowed to be ahead.
#
# This lives in the workflow rather than in deploy.sh because the on-VPS scripts
# are unversioned — they exist only on the box and can change without review.
# This is the copy that goes through review.
echo "=== Verifying $DEPLOY_DIR advanced to contain $EXPECTED_SHA ==="
cd "$DEPLOY_DIR"

if [ -z "${EXPECTED_SHA:-}" ]; then
  echo "DEPLOY VERIFICATION FAILED: EXPECTED_SHA never reached the box."
  echo "It travels via the ssh-action's envs: input — check it is listed there."
  exit 1
fi

DEPLOYED_SHA=$(git rev-parse HEAD)

if [ "${EXPECTED_REF:-}" != "$DEPLOY_BRANCH" ]; then
  # This run's ref is NOT the branch this directory tracks, so this run's commit
  # is not expected to appear in this history at all and ancestry would be a
  # guaranteed false failure.
  #
  # Moving this deployment from `main` to `development` did NOT retire this
  # branch — it swapped which side triggers it. workflow_dispatch defaults to
  # the repository's default branch, which is `main`, while this directory now
  # tracks `development`, so every hand-dispatched portfolio refresh lands
  # here. (Before the move it was the reverse.) Either way the mismatch is
  # unfixable by ancestry: `main` is PERMANENTLY ahead of `development` because
  # every promotion merges development -> main through a GitHub merge commit
  # that is never merged back, so origin/main's tip is by construction never an
  # ancestor of development. Measured 2026-09-16: 6 such commits in this repo,
  # 0 flowing the other way. Asserting ancestry would red a deploy that did
  # exactly the right thing.
  #
  # The fallback below needs refs/remotes/origin/$DEPLOY_BRANCH to exist, and
  # this directory is exactly the case where that could not be assumed: as of
  # 2026-09-16 /var/www/lendyph-backend had refs/remotes/origin/{HEAD,main,
  # staging,staging-prep/2026-04-25} and no `development` at all, because
  # `git fetch origin <branch>` only ever brought down the one ref it was asked
  # for. The fetch above now asks for `development`, and under this box's
  # default +refs/heads/*:refs/remotes/origin/* refspec that creates the
  # remote-tracking ref on the first run and maintains it after. Without that
  # fetch change this check would fail with "<no such ref on this box>".
  #
  # Assert what is still true and still worth asserting: the reset landed on the
  # tip the deploy just fetched, in this same ssh session.
  echo "NOTE: this run is on '${EXPECTED_REF:-<unset>}' but $DEPLOY_DIR tracks '$DEPLOY_BRANCH',"
  echo "      so ancestry is not assertable here; asserting HEAD == origin/$DEPLOY_BRANCH instead."
  BRANCH_TIP=$(git rev-parse --verify --quiet "refs/remotes/origin/$DEPLOY_BRANCH" || true)
  if [ -z "$BRANCH_TIP" ] || [ "$DEPLOYED_SHA" != "$BRANCH_TIP" ]; then
    echo "DEPLOY VERIFICATION FAILED: HEAD is $DEPLOYED_SHA but origin/$DEPLOY_BRANCH is ${BRANCH_TIP:-<no such ref on this box>}."
    echo "The deploy reported success but the checkout is not on the tip it just fetched."
    exit 1
  fi
  echo "OK: $DEPLOY_DIR HEAD $DEPLOYED_SHA == origin/$DEPLOY_BRANCH"
else
  # Checked separately from the ancestry test so a stale box gets a message that
  # says so, rather than git's "Not a valid commit name".
  if ! git cat-file -e "${EXPECTED_SHA}^{commit}" 2>/dev/null; then
    echo "DEPLOY VERIFICATION FAILED: $DEPLOY_DIR has no object for this run's commit $EXPECTED_SHA."
    echo "The fetch never brought it down, so this checkout cannot be serving it."
    exit 1
  fi
  if ! git merge-base --is-ancestor "$EXPECTED_SHA" "$DEPLOYED_SHA"; then
    echo "DEPLOY VERIFICATION FAILED: $DEPLOY_DIR is serving $DEPLOYED_SHA,"
    echo "which does not contain this run's commit $EXPECTED_SHA."
    echo "The deploy reported success but the checkout did not advance."
    exit 1
  fi
  echo "OK: $DEPLOY_DIR HEAD $DEPLOYED_SHA contains $EXPECTED_SHA"
fi

# --- Laravel scheduler cron (idempotent, scoped to THIS directory) ---
# Three Lendyph backends share this VPS's single root crontab:
#   /var/www/lendyph-com-api          -> api.lendyph.com          (production)
#   /var/www/lendyph-com-api-staging  -> staging-api.lendyph.com  (staging)
#   /var/www/lendyph-backend          -> api-lendyph.abedubas.dev (portfolio)
# Each needs its OWN schedule:run entry, so the guard must match this
# directory and nothing else. Matching through "&& php artisan
# schedule:run" makes " &&" the terminator, so no path can be a prefix
# of another — and it also won't be fooled by some unrelated cron that
# happens to cd into the same directory.
# flock serialises the read-modify-write: `crontab -l | ... | crontab -`
# from two environments deploying at once would otherwise silently drop
# whichever entry lost the race.
export CRON_JOB="cd /var/www/lendyph-backend && php artisan schedule:run"
export CRON_LINE="* * * * * $CRON_JOB >> /dev/null 2>&1"
flock /var/lock/lendyph-scheduler-crontab.lock bash -c 'crontab -l 2>/dev/null | grep -qF "$CRON_JOB" || (crontab -l 2>/dev/null; echo "$CRON_LINE") | crontab -'

# Fail loudly rather than leave the demo running without a scheduler.
crontab -l 2>/dev/null | grep -qF "$CRON_JOB"
echo "scheduler cron present: $CRON_LINE"

echo "Portfolio API deployed at $(date)"
