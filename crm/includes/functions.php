
/**
 * Check if current user can view cost prices.
 * Currently returns true for all users; can be extended with role/setting checks.
 *
 * @return bool
 */
function canViewCosts(): bool
{
    return true;
}
