// Usage (from the Laravel project root):  node api-tests/run-tests.mjs [--destructive]
import { spawn, spawnSync } from 'node:child_process';
import { writeFileSync, existsSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const kit = dirname(fileURLToPath(import.meta.url));
const app = resolve(kit, '..');
const win = process.platform === 'win32';
if (!existsSync(join(app, 'artisan'))) { console.error('Put this folder inside the Laravel project root.'); process.exit(1); }

// A throwaway database. Your development database is not touched.
const db = join(app, 'database', 'postman.sqlite');
writeFileSync(db, '');
const env = { ...process.env, APP_ENV: 'local', DB_CONNECTION: 'sqlite', DB_DATABASE: db, DB_URL: '',
  CACHE_STORE: 'array', QUEUE_CONNECTION: 'sync', SESSION_DRIVER: 'array', MAIL_MAILER: 'log' };
const artisan = (...a) => {
  if (spawnSync('php', ['artisan', ...a], { cwd: app, env, stdio: 'inherit' }).status !== 0) process.exit(1);
};
artisan('config:clear');
artisan('migrate:fresh', '--seed', '--force');
artisan('db:seed', '--class=ApiTestSeeder', '--force');
const ids = JSON.parse(readFileSync(join(app, 'storage', 'app', 'api-test-ids.json')));

const port = 8765;
const server = spawn('php', ['artisan', 'serve', `--port=${port}`, '--no-reload'], { cwd: app, env, stdio: 'ignore', detached: !win });
const stop = () => { try { win ? spawnSync('taskkill', ['/pid', String(server.pid), '/T', '/F']) : process.kill(-server.pid); } catch {} };
process.on('exit', stop);
process.on('SIGINT', () => process.exit(130));

const base = `http://127.0.0.1:${port}`;
let up = false;
for (let i = 0; i < 50 && !up; i++) {
  await new Promise(r => setTimeout(r, 200));
  up = await fetch(`${base}/up`).then(r => r.ok, () => false);
}
if (!up) { console.error('Server did not start.'); process.exit(1); }

const file = join(kit, 'api_learning_tests.postman_collection.json');
const folders = JSON.parse(readFileSync(file)).item.map(f => f.name)
  .filter(n => !n.startsWith('99')); // destructive requests are run by hand
const q = s => (win ? `"${s}"` : s);
const args = ['--yes', 'newman@6.2.3', 'run', q(file), '-e', q(join(kit, 'api_learning_local.postman_environment.json')),
  '--env-var', `base_url=${base}`, ...Object.entries(ids).flatMap(([k, v]) => ['--env-var', `${k}=${v}`]), '--working-dir', q(kit), '--reporters', 'cli,json',
  '--reporter-json-export', q(join(kit, 'last-run.json')), ...folders.flatMap(n => ['--folder', q(n)])];
const child = spawn('npx', args, { stdio: 'inherit', shell: win });
child.on('exit', code => process.exit(code ?? 1));
