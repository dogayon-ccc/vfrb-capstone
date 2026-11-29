#!/usr/bin/env bash
# Runs the required test set (everything except the fixture-dependent classes). Use from Git Bash: bash scripts/test-required.sh
FD='AiRecommendationTest|AiRecommendationFeedbackTest|SecurityGateTest|OrderStatusLockTest|MaterialSpecTest|MlReadinessTest'
exec php vendor/bin/phpunit --no-coverage --filter "/^(?!.*(${FD})::).*\$/" "$@"
