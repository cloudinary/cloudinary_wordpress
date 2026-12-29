#!/usr/bin/env bash
#
# Runs `wp-env start` with retries. On GitHub runners the local DNS resolver
# sometimes fails for a few seconds, and one failed lookup while wp-env pulls
# Docker images or clones WordPress fails the whole job. A real configuration
# error fails every attempt, so it still fails the job, only later.
#
# Usage: .github/scripts/wp-env-start.sh [wp-env start arguments...]

set -u

max_attempts=3
delays=(15 30)

for ((attempt = 1; attempt <= max_attempts; attempt++)); do
	echo "wp-env start: attempt ${attempt} of ${max_attempts}"

	npx wp-env start "$@"
	status=$?

	if [ "$status" -eq 0 ]; then
		exit 0
	fi

	if [ "$attempt" -eq "$max_attempts" ]; then
		echo "::error::wp-env start failed on all ${max_attempts} attempts (last exit code ${status}). See the wp-env output above."
		exit "$status"
	fi

	delay=${delays[attempt - 1]}
	echo "::warning::wp-env start attempt ${attempt} of ${max_attempts} failed (exit code ${status}). Retrying in ${delay}s."
	sleep "$delay"
done
