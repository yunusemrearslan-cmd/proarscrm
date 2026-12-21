const { execSync } = require('child_process');
module.exports = async () => {
  const db = process.env.CRM_DB_NAME || 'proars_crm_qa';
  execSync('php crm/tests/e2e_seed.php', { stdio: 'inherit', cwd: process.cwd(), env: { ...process.env, CRM_DB_NAME: db } });
};