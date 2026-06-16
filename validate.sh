#!/bin/bash
# commerce_konnect v2.0.0 - Validation Script
# Run all quality checks before commit/release

set -e

echo "========================================"
echo "commerce_konnect v2.0.0 - Quality Checks"
echo "========================================"
echo ""

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

# Counters
ERRORS=0

# Function to print section header
print_header() {
  echo ""
  echo "========================================" 
  echo "$1"
  echo "========================================"
  echo ""
}

# Function to handle errors
handle_error() {
  echo -e "${RED}✗ FAILED${NC}"
  ERRORS=$((ERRORS + 1))
}

# Function to handle success
handle_success() {
  echo -e "${GREEN}✓ PASSED${NC}"
}

# 1. PHPCS - Drupal Coding Standards
print_header "1. PHPCS - Drupal Coding Standards"
if vendor/bin/phpcs --standard=phpcs.xml; then
  handle_success
else
  handle_error
fi

# 2. PHPStan - Static Analysis (Level 8)
print_header "2. PHPStan - Static Analysis (Level 8)"
if vendor/bin/phpstan analyse --configuration=phpstan.neon; then
  handle_success
else
  handle_error
fi

# 3. PHPUnit - Unit Tests
print_header "3. PHPUnit - Unit Tests"
if vendor/bin/phpunit tests/src/Unit --coverage-text --coverage-html=build/coverage; then
  handle_success
else
  handle_error
fi

# 4. Check Test Coverage
print_header "4. Test Coverage Check (90% minimum)"
COVERAGE=$(vendor/bin/phpunit tests/src/Unit --coverage-text | grep "Lines:" | awk '{print $2}' | sed 's/%//')
if (( $(echo "$COVERAGE >= 90" | bc -l) )); then
  echo -e "${GREEN}Coverage: ${COVERAGE}% (>= 90%)${NC}"
  handle_success
else
  echo -e "${RED}Coverage: ${COVERAGE}% (< 90%)${NC}"
  handle_error
fi

# 5. Security Checks
print_header "5. Security Checks"

echo "Checking for hardcoded credentials..."
if grep -r "password\s*=\s*['\"]" src/ --exclude-dir=vendor; then
  echo -e "${RED}Found hardcoded credentials!${NC}"
  handle_error
else
  echo -e "${GREEN}No hardcoded credentials found${NC}"
fi

echo "Checking for SQL injection vulnerabilities..."
if grep -r "->query(" src/ | grep -v "getQuery()" | grep -v "@"; then
  echo -e "${YELLOW}Warning: Potential SQL injection (manual review needed)${NC}"
else
  echo -e "${GREEN}No obvious SQL injection patterns${NC}"
fi

echo "Checking for XSS vulnerabilities..."
if grep -r "echo\s\+\$" src/ | grep -v "Html::escape" | grep -v "Xss::"; then
  echo -e "${YELLOW}Warning: Potential XSS (manual review needed)${NC}"
else
  echo -e "${GREEN}No obvious XSS patterns${NC}"
fi

handle_success

# 6. Code Quality Metrics
print_header "6. Code Quality Metrics"

echo "Lines of Code:"
find src -name "*.php" -exec wc -l {} + | tail -1

echo ""
echo "Number of Classes:"
find src -name "*.php" -exec grep -l "^class " {} \; | wc -l

echo ""
echo "Number of Tests:"
find tests -name "*Test.php" | wc -l

handle_success

# 7. Validate composer.json
print_header "7. Validate composer.json"
if composer validate --strict; then
  handle_success
else
  handle_error
fi

# Final Summary
print_header "VALIDATION SUMMARY"

if [ $ERRORS -eq 0 ]; then
  echo -e "${GREEN}✓ ALL CHECKS PASSED${NC}"
  echo ""
  echo "Module is ready for:"
  echo "  - Commit to repository"
  echo "  - Release to Drupal.org"
  echo "  - Production deployment"
  exit 0
else
  echo -e "${RED}✗ ${ERRORS} CHECK(S) FAILED${NC}"
  echo ""
  echo "Please fix errors before:"
  echo "  - Committing code"
  echo "  - Creating release"
  echo "  - Deploying to production"
  exit 1
fi
