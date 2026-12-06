const mysql = require('mysql2/promise');
const { DB } = require('./config');

const pool = mysql.createPool({
  host: DB.host,
  port: DB.port,
  database: DB.database,
  user: DB.user,
  password: DB.password,
  waitForConnections: true,
  connectionLimit: 10,
  decimalNumbers: false, // Conserver les DECIMAL en string exacte
  supportBigNumbers: true,
  bigNumberStrings: true,
});

async function query(sql, params = []) {
  const [rows] = await pool.execute(sql, params);
  return rows;
}

async function setSetting(k, v) {
  await query(
    'INSERT INTO settings(k,v) VALUES(?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)',
    [k, String(v)]
  );
}

/**
 * Empile une commande pour engine.php (si une commande identique n'est pas deja en file).
 */
async function enqueueCommand(userId, type, payload) {
  const json = JSON.stringify(payload);
  const existing = await query(
    'SELECT id FROM commands WHERE type=? AND payload=? AND status IN ("new","run") LIMIT 1',
    [type, json]
  );
  if (existing.length) return existing[0].id;
  const res = await query(
    'INSERT INTO commands(user_id,type,payload,status) VALUES(?,?,?,"new")',
    [userId, type, json]
  );
  return res.insertId;
}

module.exports = { pool, query, setSetting, enqueueCommand };
