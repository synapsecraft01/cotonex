/**
 * Lance les 3 processus blockchain (Watcher, Signer, Sweeper) en processus fils separes
 * pour faciliter le demarrage local (start_wallet.bat).
 * En production, il est recommande de lancer chaque processus sur un conteneur/utilisateur isole.
 */
const { spawn } = require('child_process');
const path = require('path');

const services = [
  { name: 'watcher', script: path.join(__dirname, 'watcher.js') },
  { name: 'signer', script: path.join(__dirname, 'signer.js') },
  { name: 'sweeper', script: path.join(__dirname, 'sweeper.js') },
];

const children = [];

function startService(svc) {
  const child = spawn(process.execPath, [svc.script], { stdio: 'inherit' });
  children.push(child);
  child.on('exit', (code) => {
    console.log(`[run-all] ${svc.name} arrete (code ${code}), redemarrage dans 5 s...`);
    setTimeout(() => startService(svc), 5000);
  });
}

console.log('[run-all] Demarrage des services Self-Custody Cotonex (Ctrl+C pour arreter)...');
services.forEach(startService);

process.on('SIGINT', () => {
  children.forEach((c) => c.kill());
  process.exit(0);
});
