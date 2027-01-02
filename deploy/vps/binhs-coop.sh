#!/usr/bin/env bash
# backend/binhs-coop: this site's deploy, run on the VPS as root by the deploy gate's
# dispatcher (/usr/local/sbin/lendyph-deploy), always from the tip of the branch the
# site tracks, never from the commit that asked for it. Moved verbatim from
# .github/workflows/deploy-binhs-coop.yml (2026-11-30, separate deploy identities): the workflow now
# only asks the gate to run it, and this file is still the reviewed copy.
# The dispatcher sets TARGET (staging or production), EXPECTED_SHA and EXPECTED_REF (the workflow run's
# commit and ref), HOME=/root and a fixed PATH, as the SSH session did before.
set -e

if [ "${TARGET:?}" = "production" ]; then
  DEPLOY_DIR=/var/www/binhs-coop-backend
  DEPLOY_BRANCH=main
  # Production (Arvin, 2026-11-29, "make all things that can be switched on in production,
  # switch it on"): Linda, her open questions, AMLA monitoring and receipt share links are on.
  # Exported so config:cache (inside deploy.sh) bakes them in. Left off on purpose: CIC (the
  # lender's provider code and CIC's answers), the Member Portal (the owner's terms text) and
  # loan origination (applicants' codes need real SMS); test codes and test captures never.
  # Linda's monthly cap stays at its default (LINDA_MONTHLY_CAP, ₱1,000.00 per deployment).
  export LINDA_ENABLED=true
  export LINDA_OPEN_QUESTIONS=true
  export AMLA_MONITORING_ENABLED=true
  # Receipt share links also need the frontend proxy secret, loaded below
  # (ReceiptShareLinks::enabled()); without it they stay off and log a warning once.
  export RECEIPT_SHARE_LINKS_ENABLED=true
  # Production (Arvin, 2026-12-10, "do what is recommended"): the Existing Loans Registration wizard
  # (Kevin's 14zfbg0fjzv; approved for all five sites). Each registration records one billable event at
  # EXISTING_LOAN_REGISTRATION_FEE (default 20.00); nothing is charged from Lendy itself.
  export EXISTING_LOANS_ENABLED=true
  # Production (Arvin, 2026-12-11, "switch what is needed"): the Vendora usage feed's code (CRM sales
  # wave S4). The site's own feed stays off until its Super Admin turns it on in Settings.
  export VENDOR_USAGE_ENABLED=true
  export VENDOR_USAGE_SITE_HOST=binhs-coop.lendyph.com
  export VENDOR_USAGE_FEED_URL=https://api.binhs-coop.lendyph.com/api/vendor-usage/v1
  # The Vendora Settings Link (Arvin, 2026-12-12; contract §8): Vendora CRM production signs its
  # requests, and the site trusts the keys the delivery step above left on the box (the
  # `production` environment variable VENDOR_CRM_PUBLIC_KEYS_PRODUCTION; public, not secret).
  # Without them the settings channel answers 404.
  export VENDOR_SETTINGS_ENABLED=true
  VENDOR_CRM_KEYS_FILE="$HOME/.lendyph-vendor-crm-keys/binhs-coop-backend-production"
  if [ -s "$VENDOR_CRM_KEYS_FILE" ]; then
    VENDOR_CRM_PUBLIC_KEYS="$(sed -n 1p "$VENDOR_CRM_KEYS_FILE")"
    export VENDOR_CRM_PUBLIC_KEYS
    echo "vendor crm keys: loaded"
  else
    echo "NOTE: no Vendora CRM keys on the box; the settings channel answers 404."
  fi
  # The proxy secret, delivered by the step above (production). Exported so deploy.sh's
  # children inherit it: never echoed, never on a command line (sed gets only the path).
  # Line 1 is the secret, line 2 the source addresses the API accepts it from (empty: any).
  # With it receipt share links work: each visitor gets their own rate limit.
  PROXY_SECRET_FILE="$HOME/.lendyph-proxy-secret/binhs-coop-backend-production"
  if [ -s "$PROXY_SECRET_FILE" ]; then
    LENDYPH_PROXY_SECRET="$(sed -n 1p "$PROXY_SECRET_FILE")"
    LENDYPH_PROXY_SOURCES="$(sed -n 2p "$PROXY_SECRET_FILE")"
    export LENDYPH_PROXY_SECRET LENDYPH_PROXY_SOURCES
    echo "proxy secret: loaded"
  else
    echo "NOTE: no proxy secret on the box; X-Forwarded-For stays untrusted."
  fi
  # Linda's AI key, delivered by the step above (production). Exported so config:cache bakes
  # it in; never echoed, never on a command line. Without it Linda answers with its matcher
  # only (LINDA_DRIVER stays none).
  LINDA_KEY_FILE="$HOME/.lendyph-linda-key/binhs-coop-backend-production"
  if [ -s "$LINDA_KEY_FILE" ]; then
    LINDA_ANTHROPIC_API_KEY="$(sed -n 1p "$LINDA_KEY_FILE")"
    export LINDA_ANTHROPIC_API_KEY
    export LINDA_DRIVER=anthropic
    echo "linda key: loaded"
  else
    echo "NOTE: no Linda key on the box; Linda answers with its matcher only."
  fi
  # config:cache (inside deploy.sh) rewrites bootstrap/cache/config.php at 0644, and it now
  # holds the proxy secret and Linda's key. Put it back to 0640 (www-data owns it) when this script exits, also
  # when deploy.sh fails. A user who can't chmod it gets a warning, never a failed deploy.
  protect_config_cache() {
    f="$DEPLOY_DIR/bootstrap/cache/config.php"
    [ -f "$f" ] || return 0
    if chmod 640 "$f" 2>/dev/null; then
      echo "config cache: mode 640"
    else
      echo "::warning title=config.php left as is::could not chmod $f as $(id -un)"
    fi
  }
  trap protect_config_cache EXIT
  # While deploy.sh runs, the trap above only sets 0640 when this script exits. Close
  # bootstrap/cache to other users first, so nobody else on the box can reach config.php in
  # that window. Only when www-data keeps its access (it owns the folder or is its group) and
  # this user keeps its own (root, the owner, or in the group); otherwise warn and leave it.
  # Never fails the deploy.
  seal_cache_dir() {
    d="$DEPLOY_DIR/bootstrap/cache"
    [ -d "$d" ] || return 0
    owner="$(stat -c %U "$d" 2>/dev/null || true)"
    group="$(stat -c %G "$d" 2>/dev/null || true)"
    me="$(id -un 2>/dev/null || true)"
    if [ -z "$owner" ] || [ -z "$group" ] || [ -z "$me" ]; then
      echo "::warning title=Config cache folder left open::could not read its owner"
      return 0
    fi
    if [ "$owner" != www-data ] && [ "$group" != www-data ]; then
      echo "::warning title=Config cache folder left open::www-data reaches it only as other ($owner:$group)"
      return 0
    fi
    if [ "$me" != root ] && [ "$me" != "$owner" ] && ! id -nG "$me" 2>/dev/null | tr ' ' '\n' | grep -qxF "$group"; then
      echo "::warning title=Config cache folder left open::$me reaches it only as other ($owner:$group)"
      return 0
    fi
    if chmod o-rwx "$d" 2>/dev/null; then
      echo "config cache folder: closed to other users ($owner:$group)"
      cache_sealed=1
    else
      echo "::warning title=Config cache folder left open::could not chmod it as $me"
    fi
  }
  seal_cache_dir
else
  DEPLOY_DIR=/var/www/binhs-coop-backend-staging
  DEPLOY_BRANCH=development
  # The proxy secret, delivered by the step before this one (staging only).
  # Exported so deploy.sh's children inherit it: never echoed, never on a
  # command line (sed gets only the path). Line 1 is the secret, line 2 the
  # source addresses the API accepts it from (empty: any).
  PROXY_SECRET_FILE="$HOME/.lendyph-proxy-secret/binhs-coop-backend-staging"
  if [ -s "$PROXY_SECRET_FILE" ]; then
    LENDYPH_PROXY_SECRET="$(sed -n 1p "$PROXY_SECRET_FILE")"
    LENDYPH_PROXY_SOURCES="$(sed -n 2p "$PROXY_SECRET_FILE")"
    export LENDYPH_PROXY_SECRET LENDYPH_PROXY_SOURCES
    echo "proxy secret: loaded"
  else
    echo "NOTE: no proxy secret on the box; X-Forwarded-For stays untrusted."
  fi
  # config:cache (inside deploy.sh) rewrites bootstrap/cache/config.php at
  # 0644, and it now holds the proxy secret. Put it back to 0640 (www-data owns
  # it) when this script exits, also when deploy.sh fails. A user who can't
  # chmod it gets a warning, never a failed deploy.
  protect_config_cache() {
    f="$DEPLOY_DIR/bootstrap/cache/config.php"
    [ -f "$f" ] || return 0
    if chmod 640 "$f" 2>/dev/null; then
      echo "config cache: mode 640"
    else
      echo "::warning title=config.php left as is::could not chmod $f as $(id -un)"
    fi
  }
  trap protect_config_cache EXIT
  # Staging only: Linda is on (Arvin, 2026-11-16), and so is her AI since the owner's yes the
  # same day (#318): LINDA_DRIVER becomes anthropic below when the box holds the key delivered
  # by the deploy, else stays none (matcher only). Exported so config:cache (inside deploy.sh) bakes it in.
  export LINDA_ENABLED=true
  # Staging only: open questions (Arvin, 2026-11-17, "yes please do"; round 3 #327, #330).
  # The model writes from a pack of summary figures only, every number checked against it.
  export LINDA_OPEN_QUESTIONS=true
  # Staging only: her added topics (LLMP-229, release 1). `amla` joins once its wording is approved.
  export LINDA_PACKS=loans,savings,payments,settings,guides
  # Staging only: AMLA monitoring (Phase 6 plan §8, Arvin 2026-11-19 "Yes GO!"): events, detection
  # and screening collect from now, into AMLA tables only. No outbound channels; screens stay behind their flag.
  export AMLA_MONITORING_ENABLED=true
  # Staging only: loan origination (Arvin, 2026-11-24, finish run round 2, decision 10). qpdf
  # is on the box (installed 2026-11-24) and PDFs are checked with it. Test codes reach only
  # the reminders allow-list's staff numbers, on Test links; production refuses to boot with them.
  export LOAN_ORIGINATION_ENABLED=true
  export LOAN_ORIGINATION_OTP_TEST_CODES=true
  export LOAN_ORIGINATION_PUBLIC_URL=https://binhs-coop-staging.lendyph.com
  export LOAN_ORIGINATION_QPDF_BINARY=/usr/bin/qpdf
  # Staging only: CIC reporting (Arvin, 2026-11-28, CIC build plan decision 12). gpg 2.4.8 is on
  # the box. Test captures let staging make files; production refuses to boot with them on.
  export CIC_ENABLED=true
  export CIC_TEST_CAPTURES=true
  export CIC_GPG_BINARY=/usr/bin/gpg
  # Staging only: receipt share links (Arvin, 2026-11-24, finish run round 2, decision 6). They
  # stay off unless the proxy secret above is loaded, so each viewer has their own rate limit.
  export RECEIPT_SHARE_LINKS_ENABLED=true
  # Staging only: the Existing Loans Registration wizard (Kevin's 14zfbg0fjzv; Arvin, 2026-12-09,
  # "Approve, start building", plan D1-D12). Each registration records one billable event at
  # EXISTING_LOAN_REGISTRATION_FEE (default 20.00); nothing is charged from Lendy itself.
  export EXISTING_LOANS_ENABLED=true
  # Staging only: the Vendora usage feed (CRM sales wave S4; Arvin, 2026-12-10, "Proceed"). The code
  # is on; the site's own switch stays off until its Super Admin turns it on in Settings.
  export VENDOR_USAGE_ENABLED=true
  export VENDOR_USAGE_SITE_HOST=binhs-coop-staging.lendyph.com
  export VENDOR_USAGE_FEED_URL=https://api.binhs-coop-staging.lendyph.com/api/vendor-usage/v1
  # Staging only: the Vendora Settings Link (Arvin, 2026-12-12; contract §8). Vendora CRM staging
  # signs its requests, and the site trusts the keys the delivery step above left on the box
  # (repository variable VENDOR_CRM_PUBLIC_KEYS_STAGING; public, not secret). Without them
  # the settings channel answers 404.
  export VENDOR_SETTINGS_ENABLED=true
  VENDOR_CRM_KEYS_FILE="$HOME/.lendyph-vendor-crm-keys/binhs-coop-backend-staging"
  if [ -s "$VENDOR_CRM_KEYS_FILE" ]; then
    VENDOR_CRM_PUBLIC_KEYS="$(sed -n 1p "$VENDOR_CRM_KEYS_FILE")"
    export VENDOR_CRM_PUBLIC_KEYS
    echo "vendor crm keys: loaded"
  else
    echo "NOTE: no Vendora CRM keys on the box; the settings channel answers 404."
  fi
  # Linda's AI key, delivered by the step above (staging only). Exported so
  # config:cache bakes it in; never echoed, never on a command line. Without it
  # Linda answers with its matcher only (LINDA_DRIVER stays none).
  LINDA_KEY_FILE="$HOME/.lendyph-linda-key/binhs-coop-backend-staging"
  if [ -s "$LINDA_KEY_FILE" ]; then
    LINDA_ANTHROPIC_API_KEY="$(sed -n 1p "$LINDA_KEY_FILE")"
    export LINDA_ANTHROPIC_API_KEY
    export LINDA_DRIVER=anthropic
    echo "linda key: loaded"
  else
    echo "NOTE: no Linda key on the box; Linda answers with its matcher only."
  fi
  # While deploy.sh runs, config:cache writes config.php (which holds the proxy
  # secret and Linda's key) at 0644, and the trap above only sets 0640 when this
  # script exits, about 4 s later. Close bootstrap/cache to other users first, so
  # nobody else on the box can reach the file in that window. Only when www-data
  # keeps its access (it owns the folder or is its group) and this user keeps its
  # own (root, the owner, or in the group); otherwise warn and leave it. Never
  # fails the deploy.
  seal_cache_dir() {
    d="$DEPLOY_DIR/bootstrap/cache"
    [ -d "$d" ] || return 0
    owner="$(stat -c %U "$d" 2>/dev/null || true)"
    group="$(stat -c %G "$d" 2>/dev/null || true)"
    me="$(id -un 2>/dev/null || true)"
    if [ -z "$owner" ] || [ -z "$group" ] || [ -z "$me" ]; then
      echo "::warning title=Config cache folder left open::could not read its owner"
      return 0
    fi
    if [ "$owner" != www-data ] && [ "$group" != www-data ]; then
      echo "::warning title=Config cache folder left open::www-data reaches it only as other ($owner:$group)"
      return 0
    fi
    if [ "$me" != root ] && [ "$me" != "$owner" ] && ! id -nG "$me" 2>/dev/null | tr ' ' '\n' | grep -qxF "$group"; then
      echo "::warning title=Config cache folder left open::$me reaches it only as other ($owner:$group)"
      return 0
    fi
    if chmod o-rwx "$d" 2>/dev/null; then
      echo "config cache folder: closed to other users ($owner:$group)"
      cache_sealed=1
    else
      echo "::warning title=Config cache folder left open::could not chmod it as $me"
    fi
  }
  seal_cache_dir
fi

bash "$DEPLOY_DIR/deploy.sh"
# Staging: put config.php back to 0640 at once, not only when this script exits.
if declare -F protect_config_cache >/dev/null; then protect_config_cache; fi
# Did the folder stay closed while deploy.sh ran? Some deploy steps reset
# modes; say so instead of claiming the window was covered.
if [ "${cache_sealed:-}" = 1 ]; then
  mode="$(stat -c %A "$DEPLOY_DIR/bootstrap/cache" 2>/dev/null || true)"
  case "$mode" in
    *---) echo "config cache folder: still closed to other users ($mode)" ;;
    *) echo "::warning title=Config cache folder reopened::deploy.sh changed it to $mode; config.php was reachable until the reset" ;;
  esac
fi

# --- The scheduler: one schedule:run line for THIS folder ---------------------
# binhs-coop's boxes ran the scheduler only from a crontab line added by hand,
# which nothing installed or checked, while deploy-staging.yml,
# deploy-production.yml and deploy-portfolio.yml each install theirs. Without
# it, CSV imports never advance and the nightly jobs (penalties, past-due
# notices, portfolio snapshots) never run.
# A line for this folder in ANY common form, in any crontab or /etc/cron.d,
# counts as present: a second line would run every scheduled job twice a
# minute. The terminator after the folder ("cd DIR " / "cd DIR;" / "cd DIR&"
# or "DIR/artisan ") keeps production's /var/www/binhs-coop-backend from
# matching staging's longer /var/www/binhs-coop-backend-staging.
sched_lines() {
  { crontab -l 2>/dev/null
    for f in /var/spool/cron/crontabs/*; do [ -r "$f" ] && cat "$f"; done
    cat /etc/crontab /etc/cron.d/* 2>/dev/null
  } | grep -v '^[[:space:]]*#' | grep -F 'schedule:run' \
    | grep -E "(cd ${DEPLOY_DIR}( |;|&)|${DEPLOY_DIR}/artisan )" | sort -u || true
}
if [ -z "$(sched_lines)" ]; then
  # Same line shape and same lock as the other three deploy workflows, so
  # two environments deploying at once can't drop each other's entry.
  export CRON_JOB="cd $DEPLOY_DIR && php artisan schedule:run"
  export CRON_LINE="* * * * * $CRON_JOB >> /dev/null 2>&1"
  flock /var/lock/lendyph-scheduler-crontab.lock bash -c 'crontab -l 2>/dev/null | grep -qF "$CRON_JOB" || (crontab -l 2>/dev/null; echo "$CRON_LINE") | crontab -'
  echo "scheduler cron added: $CRON_LINE"
fi
# Fail loudly rather than leave the box without a scheduler.
if [ -z "$(sched_lines)" ]; then
  echo "::error title=No scheduler::no schedule:run line for $DEPLOY_DIR"
  exit 1
fi
echo "scheduler cron present for $DEPLOY_DIR"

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
# `git fetch origin <branch>` + `git reset --hard origin/<branch>`, so it ships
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
  # guaranteed false failure. Not hypothetically: workflow_dispatch defaults to
  # the repository's default branch, which is `main` in both repos, and `main`
  # is PERMANENTLY ahead of `development` here — every promotion merges
  # development -> main through a GitHub merge commit that is never merged back,
  # so origin/main's tip is by construction never an ancestor of development.
  # Measured 2026-09-16: 6 such commits in the backend, 10 in the frontend, with
  # 0 flowing the other way. A hand-dispatched staging deploy — which is how
  # binhs-coop is actually released — would therefore fail EVERY time on a
  # deploy that did exactly the right thing. `git fetch origin <branch>` also
  # fetches only that one ref, so the other branch's object may not exist on the
  # box at all (/var/www/binhs-coop-backend and /var/www/lendyph-backend have no
  # refs/remotes/origin/development), which would fail with a confusing
  # "Not a valid commit name" instead.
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
