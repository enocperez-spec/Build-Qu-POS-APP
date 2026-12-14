import fs from 'node:fs/promises';
import { spawn } from 'node:child_process';

const jobKey = process.env.QU_EXPORT_MODE === 'stores' ? 'qu_ei_stores_csv' : 'qu_ei_terminals_csv';
const statePath = '.qu-worker-claim.json';
const endpoint = process.env.QU_APP_WORKER_URL || 'https://quposapp.qupostech.com/api/automation-worker.php';
const token = process.env.QU_APP_IMPORT_TOKEN;
if (!token) throw new Error('Missing QU_APP_IMPORT_TOKEN.');
async function api(input) {
  const response = await fetch(endpoint, {
    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-QU-Import-Token': token },
    body: JSON.stringify(input), signal: AbortSignal.timeout(45000),
  });
  const result = await response.json();
  if (!response.ok || !result.ok) throw new Error(result.error || `Worker HTTP ${response.status}`);
  return result;
}
if (process.argv[2] === 'claim') {
  const { claim } = await api({ action: 'claim', jobKey });
  if (claim) await fs.writeFile(statePath, JSON.stringify(claim), { mode: 0o600 });
  if (process.env.GITHUB_OUTPUT) await fs.appendFile(process.env.GITHUB_OUTPUT, `claimed=${Boolean(claim)}\n`);
  console.log(claim ? `Claimed ${jobKey} request ${claim.logId}.` : `No queued or due ${jobKey} export.`);
} else if (process.argv[2] === 'run') {
  const claim = JSON.parse(await fs.readFile(statePath, 'utf8'));
  let success = false;
  let error = 'Export failed.';
  try {
    await fs.rm('.qu-export-error.txt', { force: true });
    await new Promise((resolve, reject) => {
      const child = spawn(process.execPath, ['qu-cloud-export-and-import.mjs'], {
        stdio: 'inherit', env: { ...process.env, QU_TRIGGER_TYPE: claim.triggerType, QU_EXPORT_ERROR_FILE: '.qu-export-error.txt' },
      });
      child.once('error', reject);
      child.once('exit', code => code === 0 ? resolve() : reject(new Error(`QU export failed (exit ${code}). See workflow diagnostics.`)));
    });
    success = true;
  } catch (reason) {
    error = await fs.readFile('.qu-export-error.txt', 'utf8').catch(() => reason.message);
  }
  await api({ action: 'finish', ...claim, success, error: success ? undefined : error });
  await fs.unlink(statePath);
  if (!success) throw new Error(error);
} else if (process.argv[2] === 'fail') {
  try {
    const claim = JSON.parse(await fs.readFile(statePath, 'utf8'));
    await api({ action: 'finish', ...claim, success: false, error: 'Worker setup or execution failed. See GitHub Actions diagnostics.' });
    await fs.unlink(statePath);
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
  }
} else {
  throw new Error('Use claim, run, or fail.');
}
