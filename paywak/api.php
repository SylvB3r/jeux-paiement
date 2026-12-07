<?php
/*
 * Moteur Multijoueur Asynchrone "Donjons & Transactions — La Jungle de la Prod" (v72 — Transaction Quest Monétique)
 * Compatible PHP 5.6 / 7.x / 8.x (sans base SQL externe, sans cron, sans Composer)
 * Stockage JSON atomique verrouillé par flock() dans _paywak_saves/ (hors Git)
 *
 * CHANGELOG v71 -> v72 ("Transaction Quest" — Personnalisation Monétique / Dust) :
 * - [v71.1 #1] Fix Grenade : sélection via item_id (ou 1er slot='throw'), lecture avant array_splice, dégâts = cat[id]['dmg'] - floor(DEF/3).
 * - [v71.1 #2] Purge des objets fantômes : bots et boutique utilisent pistolet_cb et arc_webhook (plus de rouleau ni webhook).
 * - [v71.1 #3] Boutique unifiée : source unique pw_shop_prices() renvoyée dans state['prices'] (ajout failover_502=14, cb_double=32, waf_ko=34).
 * - [v71.1 #4] Malus WAF : vérifie arm_torso === 'waf_ko' (et non plus l'ancien champ armor).
 * - [v71.1 #5] Tir ami : 0 XP, 0 butin, 0 kill compté entre membres d'une même guilde (hors marchand), −2 Confiance et log satirique.
 * - [v71.1 #6] Sécurité adm_pa : n'expose PA et Tokens des autres joueurs que si adm_token est validé côté serveur (SHA-256/SHA-1).
 * - [v71.1 #7] Anonymisation RGPD audit.json : IP remplacée par substr(sha1('pw_ip_salt_' . date('Y-m') . $ip), 0, 12).
 * - [v71.1 #8] Migration transparente v71 : copie armor -> arm_torso si vide, conserve armor en lecture seule, préserve niveaux/Tokens/sacs.
 * - [v72.1] Catalogue enrichi Monétique + fx_power dans pw_item_power() : lame_idem, arc_retry, casque_dfp, gants_hf, bottes_mc, elixir_lettrage.
 * - [v72.2] Nouvelles tuiles (map_version=2) : 6=Boutique (4 quadrants), 7=Route acquéreur (x2 sur Bus API), 8=Coffre Settlement en (9,9) pacifié.
 * - [v72.3] Transactions-missions (world.tx, max 60 actives, max 3 ouvertes/joueur) : tx_create, Sentinel (0..100), tx_challenge, tx_auth,
 *           tx_capture (totale/partielle), tx_collect, tx_payout (d20 >= 8), tx_refund (−20% frais, +1 Confiance), expiration 2h & purge 24h.
 * - [v72.4] Jauge Confiance (trust 0..10, départ 5) : tx_create à 0 PA dès 8+, malus Sentinel +15 à 2 ou moins.
 * - [v72.5] Logs structurés rétro-compatibles (champ meta) et télémétrie d'équilibrage atomique dans data/stats.json sous flock().
 * - [v72.6] Météo de prod sans cron (world.event : black_friday, webhooks_late, no_route, refusals_spike, reco_missing, freeze_mep).
 */
@ini_set('display_errors', '0');
error_reporting(0);
if (function_exists('date_default_timezone_set')) { @date_default_timezone_set('Europe/Paris'); }

/* En-têtes CORS pour autoriser l'interface hébergée sur GitHub Pages (https://sylvb3r.github.io) */
$reqOrigin = isset($_SERVER['HTTP_ORIGIN']) ? trim((string)$_SERVER['HTTP_ORIGIN']) : '*';
header('Access-Control-Allow-Origin: ' . ($reqOrigin !== '' ? $reqOrigin : '*'));
header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, X-Requested-With');
header('Access-Control-Allow-Private-Network: true');
header('Access-Control-Max-Age: 86400');
if (isset($_SERVER['REQUEST_METHOD']) && strtoupper((string)$_SERVER['REQUEST_METHOD']) === 'OPTIONS') {
    header('HTTP/1.1 200 OK');
    exit;
}

header('HTTP/1.1 200 OK');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/* Coffre de sauvegarde DÉPORTÉ (_paywak_saves/) hors de Git :
 * Jamais versionné dans GitHub (.gitignore), protégé par .htaccess contre tout accès HTTP direct !
 */
/* Détection automatique de la racine (compatible /jeux/paywak/api.php sur Free.fr ET /paywak/api.php en autonome) */
$parent2 = dirname(dirname(__FILE__));
$parent3 = dirname($parent2);
if (@is_dir($parent3 . '/_paywak_saves') || @is_file($parent3 . '/partage.php') || basename($parent2) === 'jeux') {
    $repoRootDir = $parent3;
} else {
    $repoRootDir = $parent2;
}
$vaultDir  = $repoRootDir . '/_paywak_saves';
$legacyDir = dirname(__FILE__) . '/data';

if (!@is_dir($vaultDir)) {
    @mkdir($vaultDir, 0755);
}
if (!@is_dir($legacyDir)) {
    @mkdir($legacyDir, 0755);
}
$dataDir = @is_dir($vaultDir) ? $vaultDir : $legacyDir;

foreach (array($vaultDir, $legacyDir) as $_protDir) {
    if (@is_dir($_protDir)) {
        $_ht = $_protDir . '/.htaccess';
        if (!@file_exists($_ht)) {
            $_fph = @fopen($_ht, 'wb');
            if ($_fph) { @fwrite($_fph, "Order Allow,Deny\nDeny from all\n"); @fclose($_fph); }
        }
    }
}

foreach (array('world.json', 'audit.json', 'stats.json') as $_migFile) {
    $_oldF = $legacyDir . '/' . $_migFile;
    $_newF = $dataDir . '/' . $_migFile;
    if ($dataDir !== $legacyDir && !@file_exists($_newF) && @is_file($_oldF) && @filesize($_oldF) > 2) {
        @copy($_oldF, $_newF);
    }
}

$worldFile     = $dataDir . '/world.json';
$auditFile     = $dataDir . '/audit.json';
$statsFile     = $dataDir . '/stats.json';
$adminAuthFile = $dataDir . '/admin_auth.json';

$GRID_W = 20;
$GRID_H = 20;
$MAX_PA = 24;
$PA_REGEN_SEC = 900; /* +1 PA toutes les 15 minutes (4 PA / heure) */

/* Empreintes admin autonomes (code initial d'installation : PROD72, modifiable à chaud dans _paywak_saves/admin_auth.json) */
$PW_DEFAULT_AUTH_HASH = 'd7d7ef18e4958fe1f6fd22341328b8833b650fd474e854087a85a9786e2aa07c';
$PW_ADMIN_SHA256      = 'c545847dec1c546b00fd6b8c307033922f672df275555f56d0ef509a6880cabc';
$PW_ADMIN_SHA1        = 'f73bab057815cd278af35adf9863f0ffddfbc045';

function pw_load_admin_cfg($adminAuthFile, $defAuthHash, $defSha256, $defSha1) {
    $cfg = array(
        'auth_hash'  => $defAuthHash,
        'php_sha256' => $defSha256,
        'php_sha1'   => $defSha1,
        'customized' => false
    );
    if (@is_file($adminAuthFile)) {
        $raw = (string)@file_get_contents($adminAuthFile);
        $dec = ($raw !== '') ? @json_decode($raw, true) : null;
        if (is_array($dec) && !empty($dec['php_sha256']) && !empty($dec['auth_hash'])) {
            $cfg['auth_hash']  = (string)$dec['auth_hash'];
            $cfg['php_sha256'] = (string)$dec['php_sha256'];
            $cfg['php_sha1']   = isset($dec['php_sha1']) ? (string)$dec['php_sha1'] : $defSha1;
            $cfg['customized'] = true;
        }
    }
    return $cfg;
}

$PW_ADM_CFG = pw_load_admin_cfg($adminAuthFile, $PW_DEFAULT_AUTH_HASH, $PW_ADMIN_SHA256, $PW_ADMIN_SHA1);

function pw_verify_admin_token($admCfg) {
    $tok = '';
    if (isset($_REQUEST['adm_token'])) {
        $tok = trim((string)$_REQUEST['adm_token']);
    } elseif (isset($_REQUEST['t'])) {
        $tok = trim((string)$_REQUEST['t']);
    }
    if ($tok === '' || strlen($tok) > 128) return false;
    $payload = 'pw-php-verify-v1:' . $tok;
    if (function_exists('hash')) {
        return (hash('sha256', $payload) === $admCfg['php_sha256']);
    }
    return (sha1($payload) === $admCfg['php_sha1']);
}

function pw_client_ip_tag() {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '0.0.0.0';
    return substr(sha1('pw_ip_salt_' . date('Y-m') . $ip), 0, 12);
}

function pw_append_audit($auditFile, $evt, $pId, $pName, $coords, $detail) {
    $afp = @fopen($auditFile, 'c+b');
    if (!$afp) {
        if (!@file_exists($auditFile)) {
            $tf = @fopen($auditFile, 'wb');
            if ($tf) { @fwrite($tf, '[]'); @fclose($tf); }
        }
        $afp = @fopen($auditFile, 'r+b');
    }
    if (!$afp) return;
    @flock($afp, LOCK_EX);
    $raw = '';
    while (!feof($afp)) { $raw .= fread($afp, 8192); }
    $arr = ($raw !== '') ? @json_decode($raw, true) : array();
    if (!is_array($arr)) $arr = array();
    array_unshift($arr, array(
        'ts'     => time(),
        'time'   => date('d/m H:i:s'),
        'ip'     => pw_client_ip_tag(),
        'evt'    => (string)$evt,
        'pid'    => (string)$pId,
        'name'   => (string)$pName,
        'pos'    => (string)$coords,
        'detail' => (string)$detail
    ));
    if (count($arr) > 250) {
        $arr = array_slice($arr, 0, 250);
    }
    $enc = function_exists('json_encode') ? @json_encode($arr) : '';
    if ($enc !== '' && $enc !== false) {
        @ftruncate($afp, 0);
        @rewind($afp);
        @fwrite($afp, $enc);
        @fflush($afp);
    }
    @flock($afp, LOCK_UN);
    @fclose($afp);
}

function pw_flush_stats($statsFile, $deltas) {
    if (!is_array($deltas) || count($deltas) === 0) return;
    $sfp = @fopen($statsFile, 'c+b');
    if (!$sfp) {
        if (!@file_exists($statsFile)) {
            $tf = @fopen($statsFile, 'wb');
            if ($tf) { @fwrite($tf, '{}'); @fclose($tf); }
        }
        $sfp = @fopen($statsFile, 'r+b');
    }
    if (!$sfp) return;
    @flock($sfp, LOCK_EX);
    $raw = '';
    while (!feof($sfp)) { $raw .= fread($sfp, 8192); }
    $st = ($raw !== '') ? @json_decode($raw, true) : array();
    if (!is_array($st)) $st = array();
    $buckets = array('actions', 'items_used', 'guilds', 'tx_final');
    foreach ($buckets as $bk) {
        if (!isset($st[$bk]) || !is_array($st[$bk])) $st[$bk] = array();
        if (isset($deltas[$bk]) && is_array($deltas[$bk])) {
            foreach ($deltas[$bk] as $k => $inc) {
                $cur = isset($st[$bk][$k]) ? (int)$st[$bk][$k] : 0;
                $st[$bk][$k] = $cur + (int)$inc;
            }
        }
    }
    $st['updated_at'] = time();
    $enc = function_exists('json_encode') ? @json_encode($st) : '';
    if ($enc !== '' && $enc !== false) {
        @ftruncate($sfp, 0);
        @rewind($sfp);
        @fwrite($sfp, $enc);
        @fflush($sfp);
    }
    @flock($sfp, LOCK_UN);
    @fclose($sfp);
}

function pw_stat_inc(&$deltas, $bucket, $key, $amount) {
    if ($key === '') return;
    if (!isset($deltas[$bucket])) $deltas[$bucket] = array();
    $cur = isset($deltas[$bucket][$key]) ? (int)$deltas[$bucket][$key] : 0;
    $deltas[$bucket][$key] = $cur + (int)$amount;
}

function pw_json_out($arr) {
    if (function_exists('json_encode')) {
        $s = defined('JSON_UNESCAPED_UNICODE') ? @json_encode($arr, JSON_UNESCAPED_UNICODE) : @json_encode($arr);
        if ($s !== false && $s !== null && $s !== '') {
            echo $s;
            exit;
        }
    }
    $okFlag = (is_array($arr) && !empty($arr['ok'])) ? 'true' : 'false';
    $errTxt = (is_array($arr) && isset($arr['error'])) ? str_replace('"', "'", (string)$arr['error']) : 'Encodage JSON impossible';
    echo '{"ok":' . $okFlag . ',"error":"' . $errTxt . '","players":[],"logs":[],"ground":{},"catalog":{},"prices":{},"tx":{}}';
    exit;
}

function pw_shop_prices() {
    return array(
        'rollback'        => 8,
        'failover_502'    => 14,
        'csv'             => 16,
        'chargeback'      => 16,
        'cafe'            => 18,
        'bottes_mc'       => 20,
        'elixir_lettrage' => 22,
        'casque_dfp'      => 22,
        'gants_hf'        => 24,
        'lame_idem'       => 24,
        'grenade_504'     => 24,
        'arc_retry'       => 25,
        'arc_webhook'     => 26,
        'scoring'         => 28,
        'tds2'            => 28,
        'cb_double'       => 32,
        'waf_ko'          => 34
    );
}

function pw_catalog() {
    return array(
        /* Armes historiques & v95 */
        'tpe98'           => array('id'=>'tpe98',           'name'=>'TPE en fonte de 1998',                  'slot'=>'weapon', 'wkind'=>'mêlée',    'atk'=>3, 'def'=>0, 'rng'=>1, 'fx_power'=>0, 'ico'=>'📟', 'desc'=>'+3 ATQ mêlée (lourd par le câble série)'),
        'scoring'         => array('id'=>'scoring',         'name'=>'Règle de Scoring Trop Sévère',          'slot'=>'weapon', 'wkind'=>'mêlée',    'atk'=>5, 'def'=>0, 'rng'=>1, 'fx_power'=>0, 'ico'=>'🚨', 'desc'=>'+5 ATQ mêlée (bloque même sa grand-mère)'),
        'regex'           => array('id'=>'regex',           'name'=>'Regex non documentée de 2011',          'slot'=>'weapon', 'wkind'=>'mêlée',    'atk'=>4, 'def'=>1, 'rng'=>1, 'fx_power'=>0, 'ico'=>'🧬', 'desc'=>'+4 ATQ mêlée, +1 DEF (illisible)'),
        'cb_double'       => array('id'=>'cb_double',       'name'=>'Double-Capture CB à l\'aveugle',        'slot'=>'weapon', 'wkind'=>'mêlée',    'atk'=>6, 'def'=>0, 'rng'=>1, 'fx_power'=>0, 'ico'=>'💳', 'desc'=>'+6 ATQ mêlée (« C\'était juste une pré-auth ! »)'),
        'pistolet_cb'     => array('id'=>'pistolet_cb',     'name'=>'Pistolet à Rafale de Tickets CB',       'slot'=>'weapon', 'wkind'=>'pistolet', 'atk'=>3, 'def'=>0, 'rng'=>2, 'fx_power'=>0, 'ico'=>'🔫', 'desc'=>'+3 ATQ · Pistolet portée 2 (rafale thermique)'),
        'arc_webhook'     => array('id'=>'arc_webhook',     'name'=>'Arc Long à Webhooks HTTP',              'slot'=>'weapon', 'wkind'=>'arc',      'atk'=>4, 'def'=>0, 'rng'=>3, 'fx_power'=>0, 'ico'=>'🏹', 'desc'=>'+4 ATQ · Arc portée 3 (flèches POST asynchrones)'),
        'arc_3ds'         => array('id'=>'arc_3ds',         'name'=>'Arbalète à Défi 3-D Secure',            'slot'=>'weapon', 'wkind'=>'arc',      'atk'=>5, 'def'=>0, 'rng'=>3, 'fx_power'=>0, 'ico'=>'🎯', 'desc'=>'+5 ATQ · Arbalète portée 3 (carreau biométrique)'),
        'token_vault'     => array('id'=>'token_vault',     'name'=>'Dague de Tokenisation Sûre',            'slot'=>'weapon', 'wkind'=>'mêlée',    'atk'=>4, 'def'=>1, 'rng'=>1, 'fx_power'=>0, 'ico'=>'🗡️', 'desc'=>'+4 ATQ mêlée, +1 DEF (remplace le PAN sensible)'),
        'retry_cannon'    => array('id'=>'retry_cannon',    'name'=>'Lance-Retries Asynchrone',              'slot'=>'weapon', 'wkind'=>'pistolet', 'atk'=>4, 'def'=>0, 'rng'=>2, 'fx_power'=>0, 'ico'=>'🔁', 'desc'=>'+4 ATQ · Portée 2 (backoff exponentiel)'),
        'hpp_bow'         => array('id'=>'hpp_bow',         'name'=>'Arc de Hosted Payment Page',            'slot'=>'weapon', 'wkind'=>'arc',      'atk'=>5, 'def'=>0, 'rng'=>3, 'fx_power'=>0, 'ico'=>'🏹', 'desc'=>'+5 ATQ · Portée 3 (redirection sans friction)'),

        /* Grenades */
        'chargeback'      => array('id'=>'chargeback',      'name'=>'Grenade de Chargeback Massif',          'slot'=>'throw',  'wkind'=>'grenade',  'dmg'=>13,'rng'=>3, 'fx_power'=>0, 'ico'=>'💣', 'desc'=>'Grenade portée 3 (13 dégâts − DEF/3)'),
        'grenade_504'     => array('id'=>'grenade_504',     'name'=>'Grenade à Fragmentation Timeout 504',   'slot'=>'throw',  'wkind'=>'grenade',  'dmg'=>16,'rng'=>3, 'fx_power'=>0, 'ico'=>'🧨', 'desc'=>'Grenade portée 3 (16 dégâts − DEF/3)'),

        /* Protections 4 zones corporelles */
        'casque_hsm'      => array('id'=>'casque_hsm',      'name'=>'Casque HSM Blindé',                     'slot'=>'armor',  'body'=>'head',     'atk'=>1, 'def'=>2, 'rng'=>0, 'fx_power'=>0, 'ico'=>'🪖', 'desc'=>'[Tête] +2 DEF, +1 ATQ (clés cryptographiques)'),
        'sentinel_helm'   => array('id'=>'sentinel_helm',   'name'=>'Visière Sentinelle Anti-Fraude',        'slot'=>'armor',  'body'=>'head',     'atk'=>1, 'def'=>3, 'rng'=>0, 'fx_power'=>0, 'ico'=>'🛡️', 'desc'=>'[Tête] +3 DEF, +1 ATQ (signaux suspects)'),
        'tds2'            => array('id'=>'tds2',            'name'=>'Plastron 3-D Secure v2',                'slot'=>'armor',  'body'=>'torso',    'atk'=>0, 'def'=>4, 'rng'=>0, 'fx_power'=>0, 'ico'=>'🦺', 'desc'=>'[Torse] +4 DEF (empreinte obligatoire)'),
        'postit'          => array('id'=>'postit',          'name'=>'Gilet Post-it « Ça marche en pré-prod »','slot'=>'armor', 'body'=>'torso',    'atk'=>1, 'def'=>3, 'rng'=>0, 'fx_power'=>0, 'ico'=>'🧥', 'desc'=>'[Torse] +3 DEF, +1 ATQ (mauvaise foi)'),
        'waf_ko'          => array('id'=>'waf_ko',          'name'=>'Cuirasse WAF « Bloquer tout »',         'slot'=>'armor',  'body'=>'torso',    'atk'=>0, 'def'=>5, 'rng'=>0, 'fx_power'=>0, 'ico'=>'🛡️', 'desc'=>'[Torse] +5 DEF, mais +1 PA aux assauts'),
        'payout_vest'     => array('id'=>'payout_vest',     'name'=>'Harnais de Settlement & Payout',        'slot'=>'armor',  'body'=>'torso',    'atk'=>1, 'def'=>4, 'rng'=>0, 'fx_power'=>0, 'ico'=>'💼', 'desc'=>'[Torse] +4 DEF, +1 ATQ (trésorerie consolidée)'),
        'cloudflare'      => array('id'=>'cloudflare',      'name'=>'Gants Captcha Feux Tricolores',         'slot'=>'armor',  'body'=>'hands',    'atk'=>0, 'def'=>2, 'rng'=>0, 'fx_power'=>0, 'ico'=>'🧤', 'desc'=>'[Mains] +2 DEF (fait rager les bots)'),
        'gants_pci'       => array('id'=>'gants_pci',       'name'=>'Gants Nitriles PCI-DSS',                'slot'=>'armor',  'body'=>'hands',    'atk'=>1, 'def'=>2, 'rng'=>0, 'fx_power'=>0, 'ico'=>'🥊', 'desc'=>'[Mains] +2 DEF, +1 ATQ (manipulation sûre)'),
        'acquirer_glv'    => array('id'=>'acquirer_glv',    'name'=>'Gantelets Routage Acquéreur',           'slot'=>'armor',  'body'=>'hands',    'atk'=>2, 'def'=>2, 'rng'=>0, 'fx_power'=>0, 'ico'=>'🤝', 'desc'=>'[Mains] +2 DEF, +2 ATQ (multi-acquéreur)'),
        'bottes_504'      => array('id'=>'bottes_504',      'name'=>'Bottes Failover Anti-Timeout',          'slot'=>'armor',  'body'=>'feet',     'atk'=>0, 'def'=>2, 'rng'=>0, 'fx_power'=>0, 'ico'=>'🥾', 'desc'=>'[Pieds] +2 DEF (esquive les coupures réseau)'),
        'friction_bts'    => array('id'=>'friction_bts',    'name'=>'Bottes Frictionless 3-DS',              'slot'=>'armor',  'body'=>'feet',     'atk'=>0, 'def'=>3, 'rng'=>0, 'fx_power'=>0, 'ico'=>'👟', 'desc'=>'[Pieds] +3 DEF (fluidité sans challenge)'),

        /* Consommables */
        'rollback'        => array('id'=>'rollback',        'name'=>'Fiole Rollback d\'urgence',             'slot'=>'consum', 'hp'=>14, 'pa'=>0,  'fx_power'=>0, 'ico'=>'🧪', 'desc'=>'[Soin] Restaure +14 PV de SLA (1 PA)'),
        'csv'             => array('id'=>'csv',             'name'=>'Élixir CSV Réconciliation au centime',  'slot'=>'consum', 'hp'=>25, 'pa'=>0,  'fx_power'=>0, 'ico'=>'⚗️', 'desc'=>'[Soin] Miracle comptable : +25 SLA (1 PA)'),
        'failover_502'    => array('id'=>'failover_502',    'name'=>'Potion Bascule Failover HTTP 502',      'slot'=>'consum', 'hp'=>18, 'pa'=>3,  'fx_power'=>0, 'ico'=>'🩺', 'desc'=>'[Soin] +18 SLA et +3 PA immédiats'),
        'reconcil_mix'    => array('id'=>'reconcil_mix',    'name'=>'Philtre Réconciliation & Collecte',     'slot'=>'consum', 'hp'=>22, 'pa'=>2,  'fx_power'=>0, 'ico'=>'🧾', 'desc'=>'[Soin] +22 SLA et +2 PA (rapprochement net)'),
        'cafe'            => array('id'=>'cafe',            'name'=>'Gobelet café machine Open-Space',       'slot'=>'consum', 'hp'=>0,  'pa'=>5,  'fx_power'=>0, 'ico'=>'☕', 'desc'=>'[Énergie] Goût carton, +5 PA immédiats'),

        /* Nouveaux objets v72 « Transaction Quest » (Monétique / Dust) avec fx_power */
        'lame_idem'       => array('id'=>'lame_idem',       'name'=>'Lame d\'Idempotence',                   'slot'=>'weapon', 'wkind'=>'mêlée',    'atk'=>3, 'def'=>0, 'rng'=>1, 'fx_power'=>3, 'ico'=>'🗡️', 'desc'=>'+3 ATQ · Ignore la double capture des webhooks tardifs (« Une fois suffit ! »)'),
        'arc_retry'       => array('id'=>'arc_retry',       'name'=>'Arc des Retries',                       'slot'=>'weapon', 'wkind'=>'arc',      'atk'=>3, 'def'=>0, 'rng'=>3, 'fx_power'=>0, 'ico'=>'🏹', 'desc'=>'+3 ATQ · Portée 3 · Sur d20 ≥ 12, rejoue gratis une auth refusée'),
        'casque_dfp'      => array('id'=>'casque_dfp',      'name'=>'Casque Device Fingerprint',             'slot'=>'armor',  'body'=>'head',     'atk'=>0, 'def'=>2, 'rng'=>0, 'fx_power'=>4, 'ico'=>'🕵️', 'desc'=>'[Tête] +2 DEF · −20 au score Sentinel (« Je reconnais ton terminal ! »)'),
        'gants_hf'        => array('id'=>'gants_hf',        'name'=>'Gants Hosted Fields',                   'slot'=>'armor',  'body'=>'hands',    'atk'=>0, 'def'=>2, 'rng'=>0, 'fx_power'=>4, 'ico'=>'🧤', 'desc'=>'[Mains] +2 DEF · Commande et capture coûtent −1 PA (min 0)'),
        'bottes_mc'       => array('id'=>'bottes_mc',       'name'=>'Bottes Multi-Canal',                    'slot'=>'armor',  'body'=>'feet',     'atk'=>0, 'def'=>1, 'rng'=>0, 'fx_power'=>3, 'ico'=>'🥾', 'desc'=>'[Pieds] +1 DEF · La tuile Legacy PHP 4 coûte 1 PA au lieu de 2'),
        'elixir_lettrage' => array('id'=>'elixir_lettrage', 'name'=>'Élixir de Lettrage',                    'slot'=>'consum', 'hp'=>12, 'pa'=>0,  'fx_power'=>5, 'ico'=>'🧾', 'desc'=>'[Soin] +12 SLA et valide d\'office le prochain Payout sans d20')
    );
}

/* Grille 20x20 v72 (map_version = 2) :
 * 0 = Tunnel Frictionless (1 PA)
 * 1 = Bus API Haute Dispo (1 PA)
 * 2 = Jungle Legacy PHP 4 (2 PA ou 1 PA avec bottes_mc, +1 Esquive)
 * 3 = Puits du Timeout 504 (Infranchissable)
 * 4 = Oasis du Black Friday (1 PA, bonus fouille)
 * 5 = Muraille PCI-DSS Niveau 1 (Infranchissable)
 * 6 = Boutique Marchande (1 PA, permet tx_create — 1 par quadrant)
 * 7 = Route Acquéreur (1 PA, tx_auth à 1 PA ; fermable par no_route — x2 sur Bus API)
 * 8 = Coffre Settlement (1 PA, tx_collect & tx_payout ; zone sûre sans assaut en 9,9)
 */
function pw_apply_v72_tiles(&$map) {
    $placements = array(
        array(3, 3, 6),
        array(16, 3, 6),
        array(3, 16, 6),
        array(16, 16, 6),
        array(5, 8, 7),
        array(14, 9, 7),
        array(9, 9, 8)
    );
    foreach ($placements as $pl) {
        $px = $pl[0];
        $py = $pl[1];
        $pt = $pl[2];
        if (isset($map[$py]) && isset($map[$py][$px])) {
            $cur = (int)$map[$py][$px];
            if ($cur === 0 || $cur === 1) {
                $map[$py][$px] = $pt;
            }
        }
    }
}

function pw_default_map() {
    $m = array(
        array(0,0,0,0,4,0,0,0,1,1,0,0,0,4,0,0,0,0,0,0),
        array(0,2,0,0,0,0,2,0,1,1,0,2,0,0,0,0,2,0,2,0),
        array(0,0,0,5,0,0,0,0,1,1,0,0,0,0,5,0,0,0,0,0),
        array(0,0,0,0,0,4,0,0,1,1,0,0,4,0,0,0,0,0,0,0),
        array(4,0,2,0,0,0,0,3,1,1,3,0,0,0,0,2,0,0,4,0),
        array(0,0,0,0,5,0,0,3,1,1,3,0,0,5,0,0,0,0,0,0),
        array(0,0,2,0,0,0,0,0,1,1,0,0,0,0,0,0,2,0,0,0),
        array(0,0,0,0,0,0,2,0,1,1,0,2,0,0,0,4,0,0,0,0),
        array(1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1),
        array(1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1,1),
        array(0,0,0,4,0,0,0,0,1,1,0,0,0,0,2,0,0,0,0,0),
        array(0,2,0,0,0,0,2,0,1,1,0,0,3,3,0,0,0,2,0,0),
        array(0,0,0,0,5,0,0,0,1,1,0,0,3,3,0,0,5,0,0,4),
        array(4,0,0,2,0,0,0,4,1,1,0,2,0,0,0,0,0,0,2,0),
        array(0,0,0,0,0,5,0,0,1,1,0,0,0,0,5,0,0,0,0,0),
        array(0,2,0,0,4,0,0,0,1,1,0,0,4,0,0,0,2,0,0,0),
        array(0,0,0,0,0,0,2,0,1,1,0,2,0,0,0,0,0,0,0,0),
        array(0,0,5,0,0,0,0,0,1,1,0,0,0,5,0,0,4,0,2,0),
        array(0,2,0,0,0,2,0,0,1,1,0,0,2,0,0,2,0,0,0,0),
        array(0,0,0,4,0,0,0,0,1,1,4,0,0,0,0,0,0,4,0,0)
    );
    pw_apply_v72_tiles($m);
    return $m;
}

function pw_is_blocked_tile($map, $x, $y) {
    if ($x < 0 || $y < 0 || $y >= count($map) || $x >= count($map[0])) return true;
    $t = (int)$map[$y][$x];
    return ($t === 3 || $t === 5);
}

function pw_find_free_spot($world, $prefCamp) {
    $map = $world['map'];
    $occ = array();
    foreach ($world['players'] as $p) {
        if ((int)$p['hp'] > 0) $occ[$p['x'] . ',' . $p['y']] = true;
    }
    for ($tries = 0; $tries < 80; $tries++) {
        if ($prefCamp === 'run' && $tries < 30) {
            $x = mt_rand(0, 7); $y = mt_rand(0, 7);
        } elseif ($prefCamp === 'chargeback' && $tries < 30) {
            $x = mt_rand(12, 19); $y = mt_rand(12, 19);
        } elseif ($prefCamp === 'marchand' && $tries < 30) {
            $x = mt_rand(12, 19); $y = mt_rand(0, 7);
        } else {
            $x = mt_rand(0, 19); $y = mt_rand(0, 19);
        }
        if (!pw_is_blocked_tile($map, $x, $y) && !isset($occ[$x . ',' . $y])) {
            return array($x, $y);
        }
    }
    return array(8, 8);
}

function pw_item_power($it) {
    $atk = isset($it['atk']) ? (float)$it['atk'] : 0.0;
    $def = isset($it['def']) ? (float)$it['def'] : 0.0;
    $rng = isset($it['rng']) ? (float)$it['rng'] : 0.0;
    $hp  = isset($it['hp'])  ? (float)$it['hp']  : 0.0;
    $pa  = isset($it['pa'])  ? (float)$it['pa']  : 0.0;
    $dmg = isset($it['dmg']) ? (float)$it['dmg'] : 0.0;
    $fx  = isset($it['fx_power']) ? (float)$it['fx_power'] : 0.0;
    $extraRng = ($rng > 1.0) ? ($rng - 1.0) : 0.0;
    return ($atk * 3.0) + ($def * 3.0) + ($extraRng * 2.5) + ($hp / 4.0) + ($pa * 2.0) + ($dmg / 2.5) + $fx;
}

function pw_enrich_catalog($cat) {
    $out = array();
    foreach ($cat as $k => $it) {
        $pwr = isset($it['power']) ? (float)$it['power'] : pw_item_power($it);
        $pwrRounded = round($pwr, 1);
        if ($pwr < 9.5) {
            $rar = 'commun';
            $lbl = 'Commun';
            $wt  = 100;
        } elseif ($pwr < 14.0) {
            $rar = 'rare';
            $lbl = 'Rare';
            $wt  = 55;
        } elseif ($pwr < 18.0) {
            $rar = 'epique';
            $lbl = 'Épique';
            $wt  = 25;
        } else {
            $rar = 'mythique';
            $lbl = 'Mythique';
            $wt  = 10;
        }
        $it['power']        = $pwrRounded;
        $it['rarity']       = $rar;
        $it['rarity_lbl']   = $lbl;
        $it['spawn_weight'] = $wt;
        $out[$k] = $it;
    }
    return $out;
}

function pw_pick_weighted_item_id($cat) {
    $totalW = 0;
    foreach ($cat as $it) {
        $totalW += isset($it['spawn_weight']) ? max(1, (int)$it['spawn_weight']) : 50;
    }
    $r = mt_rand(1, max(1, $totalW));
    $acc = 0;
    $lastKey = '';
    foreach ($cat as $k => $it) {
        $lastKey = $k;
        $acc += isset($it['spawn_weight']) ? max(1, (int)$it['spawn_weight']) : 50;
        if ($r <= $acc) return $k;
    }
    return $lastKey;
}

function pw_spawn_random_ground_items(&$world, $count, $cat = null) {
    if (!is_array($cat) || count($cat) === 0) {
        $cat = pw_enrich_catalog(pw_catalog());
    }
    $map = $world['map'];
    for ($i = 0; $i < $count; $i++) {
        if (count($world['ground']) >= 28) break;
        $x = mt_rand(0, 19);
        $y = mt_rand(0, 19);
        if (pw_is_blocked_tile($map, $x, $y)) continue;
        $k = $x . ',' . $y;
        if (!isset($world['ground'][$k])) {
            $world['ground'][$k] = pw_pick_weighted_item_id($cat);
        }
    }
}

function pw_push_combat_log(&$pl, $entry) {
    if (!isset($pl['combat_history']) || !is_array($pl['combat_history'])) {
        $pl['combat_history'] = array();
    }
    $entry['time'] = date('H:i:s');
    array_unshift($pl['combat_history'], $entry);
    if (count($pl['combat_history']) > 15) {
        $pl['combat_history'] = array_slice($pl['combat_history'], 0, 15);
    }
}

function pw_add_log(&$world, $msg, $type, $meta = null) {
    $row = array(
        'time' => date('d/m H:i'),
        'ts'   => time(),
        'type' => (string)$type,
        'text' => (string)$msg
    );
    if (is_array($meta)) {
        $row['meta'] = $meta;
    }
    array_unshift($world['logs'], $row);
    if (count($world['logs']) > 48) {
        $world['logs'] = array_slice($world['logs'], 0, 48);
    }
}

function pw_weather_catalog() {
    return array(
        'black_friday'   => array('id'=>'black_friday',   'ico'=>'🛍️', 'title'=>'Rush Black Friday',               'desc'=>'Trafic x10 sur la Gateway : déplacements +1 PA, montants des nouvelles commandes ×2 !'),
        'webhooks_late'  => array('id'=>'webhooks_late',  'ico'=>'🔁', 'title'=>'Rafale de Webhooks Tardifs',      'desc'=>'File asynchrone saturée : 20 % de risque de double capture (−1 PA, paré par Lame d\'Idempotence).'),
        'no_route'       => array('id'=>'no_route',       'ico'=>'🏦', 'title'=>'No Route to Acquirer',            'desc'=>'Un lien interbancaire est coupé : l\'une des Routes Acquéreur (🏦) refuse les autorisations.'),
        'refusals_spike' => array('id'=>'refusals_spike', 'ico'=>'📉', 'title'=>'Pic d\'Autorisations Refusées',   'desc'=>'Acquéreur Zéphyr grognon : chaque autorisation exige un d20 ≥ 9 (retry gratuit dès 12 avec Arc des Retries).'),
        'reco_missing'   => array('id'=>'reco_missing',   'ico'=>'📂', 'title'=>'Fichier de Réconciliation Absent','desc'=>'Le CSV quotidien manque sur le SFTP : les Payouts sont gelés au Coffre Settlement !'),
        'freeze_mep'     => array('id'=>'freeze_mep',     'ico'=>'🧊', 'title'=>'Gel des MEP du Vendredi',         'desc'=>'Change-freeze décrété par le Run : impossible de changer d\'arme ou d\'armure.')
    );
}

function pw_init_world() {
    $now = time();
    $w = array(
        'version'     => 72,
        'vault_dir'   => '/_paywak_saves/',
        'adm_auth_hash' => $admAuthHash,
        'map_version' => 2,
        'created'     => $now,
        'map'         => pw_default_map(),
        'players'     => array(),
        'ground'      => array(),
        'logs'        => array(),
        'tx'          => array(),
        'event'       => array(
            'id'          => '',
            'until'       => 0,
            'next_at'     => $now + mt_rand(1800, 3600),
            'closed_tile' => ''
        )
    );
    /* 4 Bots résidents (sans objets fantômes : pistolet_cb & arc_webhook) */
    $bots = array(
        array('id'=>'bot_jm',     'name'=>'Jean-Michel-Astreinte', 'camp'=>'run',        'ico'=>'🛠️', 'x'=>2,  'y'=>2,  'wpn'=>'tpe98',       'arm'=>'postit',     'taunt'=>'Qui a mergé sur master un vendredi à 17h55 ?!'),
        array('id'=>'bot_carder', 'name'=>'Bot-Carding-3000',      'camp'=>'chargeback', 'ico'=>'🤖', 'x'=>11, 'y'=>11, 'wpn'=>'regex',       'arm'=>'cloudflare', 'taunt'=>'Test 1,00 €… refusé. Test 1,00 €… refusé.'),
        array('id'=>'bot_kevin',  'name'=>'Kévin-Dropshipping',    'camp'=>'marchand',   'ico'=>'🛒', 'x'=>10, 'y'=>2,  'wpn'=>'pistolet_cb', 'arm'=>'',           'taunt'=>'Désactivez le 3DS, ça baisse ma conversion !'),
        array('id'=>'bot_celine', 'name'=>'Céline-Réconciliation', 'camp'=>'run',        'ico'=>'📊', 'x'=>3,  'y'=>10, 'wpn'=>'arc_webhook', 'arm'=>'tds2',       'taunt'=>'Il manque 0,02 € sur le lot du mardi, personne ne sort !')
    );
    foreach ($bots as $b) {
        $w['players'][$b['id']] = array(
            'id'             => $b['id'],
            'name'           => $b['name'],
            'pin_hash'       => '',
            'is_bot'         => true,
            'camp'           => $b['camp'],
            'ico'            => $b['ico'],
            'x'              => $b['x'],
            'y'              => $b['y'],
            'hp'             => 40,
            'max_hp'         => 40,
            'pa'             => 16,
            'last_pa'        => $now,
            'xp'             => 10,
            'lvl'            => 1,
            'gold'           => 15,
            'trust'          => 5,
            'payout_streak'  => 0,
            'lettrage_buff'  => false,
            'tx_created_ts'  => array(),
            'kills'          => 0,
            'deaths'         => 0,
            'weapon'         => $b['wpn'],
            'armor'          => $b['arm'],
            'arm_head'       => '',
            'arm_torso'      => $b['arm'],
            'arm_hands'      => '',
            'arm_feet'       => '',
            'heal_slot'      => 'rollback',
            'sil_style'      => 'aventurier',
            'combat_history' => array(),
            'god_mode'       => false,
            'bag'            => array('rollback'),
            'motto'          => $b['taunt'],
            'seen'           => $now
        );
    }
    pw_spawn_random_ground_items($w, 12);
    pw_add_log($w, '🚨 [#incidents-prod] Déploiement v72 « Transaction Quest » actif ! Créez des commandes en Boutique (🛒), passez Sentinel & 3-DS, autorisez (🏦) et encaissez au Coffre Settlement (🏛️).', 'sys');
    return $w;
}

/* Migration non-destructive d'une sauvegarde world.json v71 existante */
function pw_migrate_world(&$world, &$dirty) {
    $now = time();
    if (!isset($world['version']) || (int)$world['version'] < 72) {
        $world['version'] = 72;
        $dirty = true;
    }
    if (!isset($world['map_version']) || (int)$world['map_version'] < 2) {
        pw_apply_v72_tiles($world['map']);
        $world['map_version'] = 2;
        $dirty = true;
    }
    if (!isset($world['tx']) || !is_array($world['tx'])) {
        $world['tx'] = array();
        $dirty = true;
    }
    if (!isset($world['event']) || !is_array($world['event'])) {
        $world['event'] = array(
            'id'          => '',
            'until'       => 0,
            'next_at'     => $now + mt_rand(1800, 5400),
            'closed_tile' => ''
        );
        $dirty = true;
    }
    if (!isset($world['logs']) || !is_array($world['logs'])) {
        $world['logs'] = array();
        $dirty = true;
    }
    if (!isset($world['ground']) || !is_array($world['ground'])) {
        $world['ground'] = array();
        $dirty = true;
    }
    foreach ($world['ground'] as $gk => $gid) {
        if ($gid === 'rouleau') { $world['ground'][$gk] = 'pistolet_cb'; $dirty = true; }
        elseif ($gid === 'webhook') { $world['ground'][$gk] = 'arc_webhook'; $dirty = true; }
    }
    foreach ($world['players'] as $pid => $p) {
        $pChanged = false;
        /* Migration v71.1 #2 : remplacement des objets fantômes */
        if (isset($p['weapon']) && $p['weapon'] === 'rouleau') {
            $p['weapon'] = 'pistolet_cb';
            $pChanged = true;
        } elseif (isset($p['weapon']) && $p['weapon'] === 'webhook') {
            $p['weapon'] = 'arc_webhook';
            $pChanged = true;
        }
        if (isset($p['bag']) && is_array($p['bag'])) {
            foreach ($p['bag'] as $bi => $bItem) {
                if ($bItem === 'rouleau') { $p['bag'][$bi] = 'pistolet_cb'; $pChanged = true; }
                elseif ($bItem === 'webhook') { $p['bag'][$bi] = 'arc_webhook'; $pChanged = true; }
            }
        } else {
            $p['bag'] = array();
            $pChanged = true;
        }
        /* Migration v71.1 #8 : copie armor -> arm_torso si arm_torso vide, garde armor en lecture seule */
        if (!isset($p['arm_head']))  { $p['arm_head']  = ''; $pChanged = true; }
        if (!isset($p['arm_torso'])) { $p['arm_torso'] = ''; $pChanged = true; }
        if (!isset($p['arm_hands'])) { $p['arm_hands'] = ''; $pChanged = true; }
        if (!isset($p['arm_feet']))  { $p['arm_feet']  = ''; $pChanged = true; }
        if (!isset($p['armor']))     { $p['armor']     = ''; $pChanged = true; }
        if ($p['arm_torso'] === '' && $p['armor'] !== '') {
            $p['arm_torso'] = $p['armor'];
            $pChanged = true;
        }
        if ($p['armor'] !== $p['arm_torso']) {
            $p['armor'] = $p['arm_torso'];
            $pChanged = true;
        }
        /* Champs v72 par défaut */
        if (!isset($p['trust'])) { $p['trust'] = 5; $pChanged = true; }
        if (!isset($p['payout_streak'])) { $p['payout_streak'] = 0; $pChanged = true; }
        if (!isset($p['lettrage_buff'])) { $p['lettrage_buff'] = false; $pChanged = true; }
        if (!isset($p['tx_created_ts']) || !is_array($p['tx_created_ts'])) { $p['tx_created_ts'] = array(); $pChanged = true; }
        if (!isset($p['heal_slot'])) { $p['heal_slot'] = 'rollback'; $pChanged = true; }
        if (!isset($p['sil_style'])) { $p['sil_style'] = 'aventurier'; $pChanged = true; }
        if (!isset($p['combat_history']) || !is_array($p['combat_history'])) { $p['combat_history'] = array(); $pChanged = true; }
        if ($pChanged) {
            $world['players'][$pid] = $p;
            $dirty = true;
        }
    }
}

/* Évaluation sans cron de la météo de prod (45-120 min actif, puis 30-90 min calme) */
function pw_eval_weather(&$world, &$dirty) {
    $now = time();
    $wCat = pw_weather_catalog();
    $ev = $world['event'];
    if (!empty($ev['id']) && $now >= (int)$ev['until']) {
        $oldTitle = isset($wCat[$ev['id']]) ? $wCat[$ev['id']]['title'] : $ev['id'];
        $world['event'] = array(
            'id'          => '',
            'until'       => 0,
            'next_at'     => $now + mt_rand(1800, 5400),
            'closed_tile' => ''
        );
        pw_add_log($world, '🌤️ [MÉTÉO PROD] Fin de l\'épisode « ' . $oldTitle . ' » : la Gateway retrouve un SLA nominal.', 'sys');
        $dirty = true;
    } elseif (empty($ev['id']) && $now >= (int)$ev['next_at']) {
        $keys = array_keys($wCat);
        $pick = $keys[mt_rand(0, count($keys) - 1)];
        $dur = mt_rand(2700, 7200);
        $closed = '';
        if ($pick === 'no_route') {
            $closed = (mt_rand(0, 1) === 0) ? '5,8' : '14,9';
        }
        $world['event'] = array(
            'id'          => $pick,
            'until'       => $now + $dur,
            'next_at'     => 0,
            'closed_tile' => $closed
        );
        $inf = $wCat[$pick];
        pw_add_log($world, '🌩️ [MÉTÉO PROD] ' . $inf['ico'] . ' ' . $inf['title'] . ' (' . (int)round($dur / 60) . ' min) — ' . $inf['desc'], 'sys');
        $dirty = true;
    }
}

/* Évaluation périodique des transactions (expirations 2h, fin de review 30 min, purge 24h) */
function pw_eval_transactions(&$world, &$dirty, &$statDeltas) {
    if (!isset($world['tx']) || !is_array($world['tx']) || count($world['tx']) === 0) return;
    $now = time();
    $toUnset = array();
    $expJokes = array(
        'le porteur est parti chercher sa carte bleue dans son autre manteau',
        'le batch de capture dormait derrière un mutex oublié',
        'Acquéreur Zéphyr a classé la pré-autorisation aux archives départementales'
    );
    foreach ($world['tx'] as $tid => $tx) {
        $st = isset($tx['status']) ? $tx['status'] : 'created';
        /* 1) Expiration des autorisations > 2h */
        if ($st === 'authorized' && !empty($tx['expires_at']) && $now > (int)$tx['expires_at']) {
            $tx['status'] = 'expired';
            $tx['finished_at'] = $now;
            $tx['counted_final'] = true;
            $tx['history'][] = array('ts' => $now, 'to' => 'expired');
            $world['tx'][$tid] = $tx;
            $ownerId = isset($tx['owner']) ? $tx['owner'] : '';
            $guild = 'run';
            if ($ownerId !== '' && isset($world['players'][$ownerId])) {
                $world['players'][$ownerId]['trust'] = max(0, (int)$world['players'][$ownerId]['trust'] - 1);
                $guild = $world['players'][$ownerId]['camp'];
            }
            $jk = $expJokes[mt_rand(0, count($expJokes) - 1)];
            pw_add_log(
                $world,
                '⏰ [#incidents-prod] Autorisation ' . $tid . ' (' . $tx['merchant'] . ', ' . $tx['amount'] . ' Tok.) expirée après 2 h : ' . $jk . ' (−1 Confiance).',
                'expired',
                array(
                    'actor'        => $ownerId,
                    'guild'        => $guild,
                    'tx'           => $tid,
                    'status_from'  => 'authorized',
                    'status_to'    => 'expired',
                    'risk'         => (int)$tx['risk'],
                    'pa_cost'      => 0,
                    'tokens_delta' => 0,
                    'd20'          => 0
                )
            );
            pw_stat_inc($statDeltas, 'tx_final', 'expired', 1);
            $dirty = true;
            $st = 'expired';
        }
        /* 2) Déblocage des revues manuelles après 30 min (50 % accept -> created, 50 % blocked) */
        if ($st === 'review' && !empty($tx['review_until']) && $now >= (int)$tx['review_until']) {
            $ownerId = isset($tx['owner']) ? $tx['owner'] : '';
            $guild = ($ownerId !== '' && isset($world['players'][$ownerId])) ? $world['players'][$ownerId]['camp'] : 'run';
            if (mt_rand(1, 100) <= 50) {
                $tx['status'] = 'created';
                $tx['history'][] = array('ts' => $now, 'to' => 'created_after_review');
                $world['tx'][$tid] = $tx;
                pw_add_log(
                    $world,
                    '🕵️ [SENTINEL] Revue manuelle validée pour ' . $tid . ' (' . $tx['merchant'] . ') : ce n\'était pas un bot, juste un client nocturne !',
                    'auth',
                    array(
                        'actor' => $ownerId, 'guild' => $guild, 'tx' => $tid,
                        'status_from' => 'review', 'status_to' => 'created',
                        'risk' => (int)$tx['risk'], 'pa_cost' => 0, 'tokens_delta' => 0, 'd20' => 0
                    )
                );
            } else {
                $tx['status'] = 'blocked';
                $tx['finished_at'] = $now;
                $tx['counted_final'] = true;
                $tx['history'][] = array('ts' => $now, 'to' => 'blocked_after_review');
                $world['tx'][$tid] = $tx;
                pw_stat_inc($statDeltas, 'tx_final', 'blocked', 1);
                pw_add_log(
                    $world,
                    '🛑 [SENTINEL] Revue manuelle défavorable pour ' . $tid . ' (' . $tx['merchant'] . ') : livraison en relais à 4 000 km du proxy IP, transaction bloquée !',
                    'auth',
                    array(
                        'actor' => $ownerId, 'guild' => $guild, 'tx' => $tid,
                        'status_from' => 'review', 'status_to' => 'blocked',
                        'risk' => (int)$tx['risk'], 'pa_cost' => 0, 'tokens_delta' => 0, 'd20' => 0
                    )
                );
                $st = 'blocked';
            }
            $dirty = true;
        }
        /* 3) Purge au-delà de 24 h pour les statuts finaux */
        if (in_array($st, array('paid_out', 'expired', 'refunded', 'blocked'))) {
            $finAt = !empty($tx['finished_at']) ? (int)$tx['finished_at'] : (int)$tx['created'];
            if (($now - $finAt) > 86400) {
                if (empty($tx['counted_final'])) {
                    pw_stat_inc($statDeltas, 'tx_final', $st, 1);
                }
                $toUnset[] = $tid;
            }
        }
    }
    foreach ($toUnset as $rmId) {
        unset($world['tx'][$rmId]);
        $dirty = true;
    }
}

function pw_regen_all(&$world, $maxPa, $regenSec) {
    $now = time();
    foreach ($world['players'] as $pid => $p) {
        $elapsed = $now - (int)$p['last_pa'];
        if ($elapsed >= $regenSec) {
            $gain = (int)floor($elapsed / $regenSec);
            $newPa = min($maxPa, (int)$p['pa'] + $gain);
            $world['players'][$pid]['pa'] = $newPa;
            $world['players'][$pid]['last_pa'] = ($newPa >= $maxPa) ? $now : ((int)$p['last_pa'] + $gain * $regenSec);
        }
    }
}

function pw_calc_stats($p, $cat) {
    $atk = 4 + ((int)$p['lvl'] - 1) * 1;
    $def = 1 + (int)floor(((int)$p['lvl'] - 1) / 2);
    $rng = 1;
    if (!empty($p['weapon']) && isset($cat[$p['weapon']])) {
        $w = $cat[$p['weapon']];
        $atk += isset($w['atk']) ? (int)$w['atk'] : 0;
        $def += isset($w['def']) ? (int)$w['def'] : 0;
        if (isset($w['rng']) && (int)$w['rng'] > $rng) $rng = (int)$w['rng'];
    }
    $slots = array('arm_head', 'arm_torso', 'arm_hands', 'arm_feet');
    $seenIds = array();
    foreach ($slots as $sk) {
        if (!empty($p[$sk]) && isset($cat[$p[$sk]])) {
            $a = $cat[$p[$sk]];
            $atk += isset($a['atk']) ? (int)$a['atk'] : 0;
            $def += isset($a['def']) ? (int)$a['def'] : 0;
            $seenIds[$p[$sk]] = true;
        }
    }
    if (empty($p['arm_torso']) && !empty($p['armor']) && isset($cat[$p['armor']]) && !isset($seenIds[$p['armor']])) {
        $a = $cat[$p['armor']];
        $atk += isset($a['atk']) ? (int)$a['atk'] : 0;
        $def += isset($a['def']) ? (int)$a['def'] : 0;
    }
    return array('atk'=>$atk, 'def'=>$def, 'rng'=>$rng);
}

function pw_check_levelup(&$p, &$world) {
    $need = (int)$p['lvl'] * 35;
    while ((int)$p['xp'] >= $need && (int)$p['lvl'] < 15) {
        $p['lvl'] = (int)$p['lvl'] + 1;
        $p['max_hp'] = (int)$p['max_hp'] + 5;
        $p['hp'] = $p['max_hp'];
        pw_add_log($world, '🎉 PROMOTION ! ' . $p['ico'] . ' ' . $p['name'] . ' passe Grade N' . $p['lvl'] . ' (+5 SLA max et restauration complète) !', 'lvl');
        $need = (int)$p['lvl'] * 35;
    }
}

/* Animation autonome d'un bot résident (respecte la zone sûre Coffre Settlement t=8) */
function pw_tick_one_bot(&$world, $cat) {
    if (mt_rand(1, 100) > 45) return;
    $botIds = array();
    foreach ($world['players'] as $pid => $p) {
        if (!empty($p['is_bot']) && (int)$p['hp'] > 0) $botIds[] = $pid;
    }
    if (count($botIds) === 0) return;
    $bid = $botIds[mt_rand(0, count($botIds) - 1)];
    $bot = $world['players'][$bid];
    $botTile = (int)$world['map'][$bot['y']][$bot['x']];
    $st = pw_calc_stats($bot, $cat);

    if ($botTile !== 8) {
        foreach ($world['players'] as $tid => $tp) {
            if ($tid === $bid || (int)$tp['hp'] <= 0) continue;
            if ((int)$world['map'][$tp['y']][$tp['x']] === 8) continue; /* Zone sûre Settlement */
            if ($tp['camp'] === $bot['camp'] && $bot['camp'] !== 'marchand') continue;
            $dist = max(abs((int)$tp['x'] - (int)$bot['x']), abs((int)$tp['y'] - (int)$bot['y']));
            if ($dist <= $st['rng'] && mt_rand(1, 100) <= 55) {
                $ts = pw_calc_stats($tp, $cat);
                $dmg = max(2, $st['atk'] - (int)floor($ts['def'] / 2) + mt_rand(-1, 2));
                $world['players'][$tid]['hp'] = max(0, (int)$tp['hp'] - $dmg);
                pw_add_log($world, $bot['ico'] . ' ' . $bot['name'] . ' envoie un ticket P1 surprise à ' . $tp['name'] . ' (−' . $dmg . ' SLA) !', 'atk');
                if ($world['players'][$tid]['hp'] <= 0) {
                    $spot = pw_find_free_spot($world, $tp['camp']);
                    $world['players'][$tid]['hp'] = $world['players'][$tid]['max_hp'];
                    $world['players'][$tid]['x'] = $spot[0];
                    $world['players'][$tid]['y'] = $spot[1];
                    $world['players'][$tid]['deaths'] = (int)$world['players'][$tid]['deaths'] + 1;
                    $world['players'][$bid]['kills'] = (int)$world['players'][$bid]['kills'] + 1;
                    pw_add_log($world, '💥 HTTP 500 ! ' . $tp['name'] . ' tombe en rade et redémarre sur un autre nœud du cluster !', 'kill');
                }
                return;
            }
        }
    }

    $dirs = array(array(-1,0),array(1,0),array(0,-1),array(0,1),array(-1,-1),array(1,1));
    $d = $dirs[mt_rand(0, count($dirs) - 1)];
    $nx = (int)$bot['x'] + $d[0];
    $ny = (int)$bot['y'] + $d[1];
    if (!pw_is_blocked_tile($world['map'], $nx, $ny)) {
        $free = true;
        foreach ($world['players'] as $op) {
            if ((int)$op['hp'] > 0 && (int)$op['x'] === $nx && (int)$op['y'] === $ny) { $free = false; break; }
        }
        if ($free) {
            $world['players'][$bid]['x'] = $nx;
            $world['players'][$bid]['y'] = $ny;
        }
    }
}

function pw_count_active_tx($txMap, $ownerFilter = '') {
    if (!is_array($txMap)) return 0;
    $finals = array('paid_out', 'expired', 'refunded', 'blocked');
    $n = 0;
    foreach ($txMap as $tx) {
        if ($ownerFilter !== '' && (!isset($tx['owner']) || $tx['owner'] !== $ownerFilter)) continue;
        $st = isset($tx['status']) ? $tx['status'] : 'created';
        if (!in_array($st, $finals)) $n++;
    }
    return $n;
}

function pw_generate_tx_id($existingMap) {
    $hex = '0123456789ABCDEF';
    for ($attempt = 0; $attempt < 30; $attempt++) {
        $code = 'TX-' . $hex[mt_rand(0, 15)] . $hex[mt_rand(0, 15)] . $hex[mt_rand(0, 15)];
        if (!isset($existingMap[$code])) return $code;
    }
    return 'TX-' . strtoupper(substr(sha1(uniqid('', true)), 0, 4));
}

function pw_public_state($world, $myId, $cat, $maxPa, $regenSec, $isAdminVerified, $admAuthHash) {
    $now = time();
    $pubPlayers = array();
    foreach ($world['players'] as $pid => $p) {
        $st = pw_calc_stats($p, $cat);
        $nextPaIn = ($p['pa'] >= $maxPa) ? 0 : max(0, $regenSec - ($now - (int)$p['last_pa']));
        $armTorso = isset($p['arm_torso']) && $p['arm_torso'] !== '' ? $p['arm_torso'] : (isset($p['armor']) ? $p['armor'] : '');
        $item = array(
            'id'        => $p['id'],
            'name'      => $p['name'],
            'is_bot'    => !empty($p['is_bot']),
            'camp'      => $p['camp'],
            'ico'       => $p['ico'],
            'x'         => (int)$p['x'],
            'y'         => (int)$p['y'],
            'hp'        => (int)$p['hp'],
            'max_hp'    => (int)$p['max_hp'],
            'lvl'       => (int)$p['lvl'],
            'xp'        => (int)$p['xp'],
            'kills'     => (int)$p['kills'],
            'deaths'    => (int)$p['deaths'],
            'trust'     => isset($p['trust']) ? (int)$p['trust'] : 5,
            'weapon'    => $p['weapon'],
            'armor'     => $armTorso,
            'arm_head'  => isset($p['arm_head']) ? $p['arm_head'] : '',
            'arm_torso' => $armTorso,
            'arm_hands' => isset($p['arm_hands']) ? $p['arm_hands'] : '',
            'arm_feet'  => isset($p['arm_feet']) ? $p['arm_feet'] : '',
            'heal_slot' => isset($p['heal_slot']) ? $p['heal_slot'] : 'rollback',
            'sil_style' => isset($p['sil_style']) ? $p['sil_style'] : 'aventurier',
            'atk'       => $st['atk'],
            'def'       => $st['def'],
            'rng'       => $st['rng'],
            'motto'     => isset($p['motto']) ? $p['motto'] : '',
            'god_mode'  => !empty($p['god_mode'])
        );
        if ($pid === $myId) {
            $item['pa']             = (int)$p['pa'];
            $item['max_pa']         = $maxPa;
            $item['next_pa_in']     = $nextPaIn;
            $item['gold']           = (int)$p['gold'];
            $item['lettrage_buff']  = !empty($p['lettrage_buff']);
            $item['payout_streak']  = isset($p['payout_streak']) ? (int)$p['payout_streak'] : 0;
            $item['combat_history'] = isset($p['combat_history']) && is_array($p['combat_history']) ? array_values($p['combat_history']) : array();
            $item['bag']            = isset($p['bag']) && is_array($p['bag']) ? array_values($p['bag']) : array();
        } elseif ($isAdminVerified && isset($_REQUEST['adm_pa']) && $_REQUEST['adm_pa'] === '1') {
            $item['pa']   = (int)$p['pa'];
            $item['gold'] = (int)$p['gold'];
        }
        $pubPlayers[] = $item;
    }

    $wCat = pw_weather_catalog();
    $evOut = isset($world['event']) && is_array($world['event']) ? $world['event'] : array('id'=>'', 'until'=>0, 'next_at'=>0, 'closed_tile'=>'');
    if (!empty($evOut['id']) && isset($wCat[$evOut['id']])) {
        $evOut['ico']   = $wCat[$evOut['id']]['ico'];
        $evOut['title'] = $wCat[$evOut['id']]['title'];
        $evOut['desc']  = $wCat[$evOut['id']]['desc'];
    }

    return array(
        'ok'          => true,
        'version'     => 72,
        'map_version' => isset($world['map_version']) ? (int)$world['map_version'] : 2,
        'now'         => $now,
        'map'         => $world['map'],
        'ground'      => $world['ground'],
        'players'     => $pubPlayers,
        'logs'        => $world['logs'],
        'catalog'     => $cat,
        'prices'      => pw_shop_prices(),
        'tx'          => isset($world['tx']) && is_array($world['tx']) ? $world['tx'] : array(),
        'event'       => $evOut
    );
}

$fp = @fopen($worldFile, 'c+b');
if (!$fp) {
    if (!@file_exists($worldFile)) {
        $tmpFp = @fopen($worldFile, 'wb');
        if ($tmpFp) { @fwrite($tmpFp, ''); @fclose($tmpFp); }
    }
    $fp = @fopen($worldFile, 'r+b');
}
if (!$fp) {
    pw_json_out(array('ok' => false, 'error' => 'Impossible d\'ouvrir data/world.json en écriture'));
}
@flock($fp, LOCK_EX);

$raw = '';
while (!feof($fp)) {
    $raw .= fread($fp, 8192);
}
$world = ($raw !== '') ? @json_decode($raw, true) : null;
$dirty = false;
$statDeltas = array();

if (!is_array($world) || !isset($world['map']) || !isset($world['players'])) {
    $world = pw_init_world();
    $dirty = true;
} else {
    pw_migrate_world($world, $dirty);
}

$cat = pw_enrich_catalog(pw_catalog());
pw_regen_all($world, $MAX_PA, $PA_REGEN_SEC);
pw_eval_weather($world, $dirty);
pw_eval_transactions($world, $dirty, $statDeltas);

$isAdminVerified = pw_verify_admin_token($PW_ADM_CFG);
$act = isset($_REQUEST['action']) ? trim((string)$_REQUEST['action']) : 'state';
$myId = isset($_REQUEST['pid']) ? trim((string)$_REQUEST['pid']) : '';
$pin  = isset($_REQUEST['pin']) ? trim((string)$_REQUEST['pin']) : '';
$pinHash = ($pin !== '') ? sha1('pw_salt_prod_' . $pin) : '';

$flashMsg = '';
$activeEvId = (!empty($world['event']['id'])) ? $world['event']['id'] : '';

if ($act === 'paywak_admin') {
    if (!$isAdminVerified) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
        pw_json_out(array('ok' => false, 'error' => 'Accès superviseur refusé (jeton admin invalide).'));
    }
    $sub = isset($_REQUEST['sub']) ? trim((string)$_REQUEST['sub']) : 'overview';
    $adminMsg = '';

    if ($sub === 'delete_player') {
        $targetPid = isset($_REQUEST['pid']) ? trim((string)$_REQUEST['pid']) : '';
        if ($targetPid === '' || !isset($world['players'][$targetPid])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Personnage introuvable (' . $targetPid . ')'));
        }
        $removed = $world['players'][$targetPid];
        $rName = $removed['name'];
        $rPos  = '(' . ((int)$removed['x'] + 1) . ',' . ((int)$removed['y'] + 1) . ')';
        unset($world['players'][$targetPid]);
        $silent = isset($_REQUEST['silent']) && $_REQUEST['silent'] === '1';
        if (!$silent) {
            pw_add_log($world, '🧹 [SUPERVISION] L\'agent « ' . $rName . ' » ' . $rPos . ' a été retiré du cluster.', 'sys');
        } else {
            $cleanLogs = array();
            foreach ($world['logs'] as $lg) {
                if (isset($lg['text']) && strpos($lg['text'], $rName) !== false && isset($lg['type']) && $lg['type'] === 'join') continue;
                $cleanLogs[] = $lg;
            }
            $world['logs'] = $cleanLogs;
        }
        pw_append_audit($auditFile, 'ADMIN_DEL_PLAYER', $targetPid, $rName, 'ADMIN', 'Personnage supprimé ' . $rPos);
        $adminMsg = 'Personnage « ' . $rName . ' » ' . $rPos . ' supprimé.';
        $dirty = true;

    } elseif ($sub === 'edit_player') {
        $targetPid = isset($_REQUEST['pid']) ? trim((string)$_REQUEST['pid']) : '';
        if ($targetPid === '' || !isset($world['players'][$targetPid])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Personnage introuvable'));
        }
        $pl = &$world['players'][$targetPid];
        if (isset($_REQUEST['hp']) && $_REQUEST['hp'] !== '')         $pl['hp']     = max(1, min(200, (int)$_REQUEST['hp']));
        if (isset($_REQUEST['max_hp']) && $_REQUEST['max_hp'] !== '') $pl['max_hp'] = max(10, min(200, (int)$_REQUEST['max_hp']));
        if (isset($_REQUEST['pa']) && $_REQUEST['pa'] !== '')         $pl['pa']     = max(0, min(200, (int)$_REQUEST['pa']));
        if (isset($_REQUEST['gold']) && $_REQUEST['gold'] !== '')     $pl['gold']   = max(0, min(9999, (int)$_REQUEST['gold']));
        if (isset($_REQUEST['lvl']) && $_REQUEST['lvl'] !== '')       $pl['lvl']    = max(1, min(15, (int)$_REQUEST['lvl']));
        if (isset($_REQUEST['weapon']) && $_REQUEST['weapon'] !== '') {
            $pl['weapon'] = ($_REQUEST['weapon'] === '__none__') ? '' : preg_replace('/[^a-z0-9_]/', '', strtolower((string)$_REQUEST['weapon']));
        }
        if (isset($_REQUEST['armor']) && $_REQUEST['armor'] !== '') {
            $cleanArm = ($_REQUEST['armor'] === '__none__') ? '' : preg_replace('/[^a-z0-9_]/', '', strtolower((string)$_REQUEST['armor']));
            $pl['armor'] = $cleanArm;
            $pl['arm_torso'] = $cleanArm;
        }
        if (isset($_REQUEST['god_mode']) && $_REQUEST['god_mode'] !== '') {
            $pl['god_mode'] = ($_REQUEST['god_mode'] === '1' || $_REQUEST['god_mode'] === 'true');
            if ($pl['god_mode']) {
                $pl['pa'] = $MAX_PA;
                $pl['hp'] = (int)$pl['max_hp'];
            }
        }
        $pl['last_pa'] = time();
        pw_append_audit($auditFile, 'ADMIN_EDIT_PLAYER', $targetPid, $pl['name'], 'ADMIN', 'Modification superviseur');
        $adminMsg = 'Personnage « ' . $pl['name'] . ' » mis à jour.';
        $dirty = true;

    } elseif ($sub === 'delete_log') {
        $idx = isset($_REQUEST['idx']) ? (int)$_REQUEST['idx'] : -1;
        if (isset($world['logs'][$idx])) {
            array_splice($world['logs'], $idx, 1);
            $adminMsg = 'Message supprimé.';
            $dirty = true;
        }

    } elseif ($sub === 'reset_stats') {
        @file_put_contents($statsFile, '{}');
        pw_append_audit($auditFile, 'ADMIN_RESET_STATS', '', 'Admin', 'ADMIN', 'Compteurs stats.json remis à zéro');
        $adminMsg = 'Compteurs stats.json remis à zéro.';

    } elseif ($sub === 'export_save') {
        $encCur = @json_encode($world);
        @flock($fp, LOCK_UN); @fclose($fp);
        pw_json_out(array('ok' => true, 'vault_path' => '/_paywak_saves/world.json', 'world_json' => $encCur ? $encCur : $raw));

    } elseif ($sub === 'import_save') {
        $impRaw = isset($_REQUEST['world_json']) ? trim((string)$_REQUEST['world_json']) : '';
        $impDec = ($impRaw !== '') ? @json_decode($impRaw, true) : null;
        if (!is_array($impDec) || !isset($impDec['players']) || !isset($impDec['map'])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Fichier JSON de sauvegarde invalide.'));
        }
        $world = $impDec;
        $dirty = true;
        pw_append_audit($auditFile, 'ADMIN_IMPORT_SAVE', '', 'Admin', 'ADMIN', 'Restauration world.json');
        $adminMsg = 'Sauvegarde restaurée (' . count($world['players']) . ' personnages) !';

    } elseif ($sub === 'change_admin_code') {
        $newAuthH  = isset($_REQUEST['new_auth_hash']) ? trim((string)$_REQUEST['new_auth_hash']) : '';
        $newTok    = isset($_REQUEST['new_token']) ? trim((string)$_REQUEST['new_token']) : '';
        if (!preg_match('/^[a-f0-9]{64}$/', $newAuthH) || !preg_match('/^[a-f0-9]{64}$/', $newTok)) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Empreintes du nouveau code invalides.'));
        }
        $verPayload = 'pw-php-verify-v1:' . $newTok;
        $newSaveCfg = array(
            'auth_hash'  => $newAuthH,
            'php_sha256' => function_exists('hash') ? hash('sha256', $verPayload) : '',
            'php_sha1'   => sha1($verPayload),
            'updated_at' => time()
        );
        if (@file_put_contents($adminAuthFile, @json_encode($newSaveCfg)) === false) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Impossible d\'écrire dans _paywak_saves/admin_auth.json'));
        }
        pw_append_audit($auditFile, 'ADMIN_CHANGE_CODE', '', 'Admin', 'ADMIN', 'Code superviseur modifié dans _paywak_saves/admin_auth.json');
        @flock($fp, LOCK_UN); @fclose($fp);
        pw_json_out(array('ok' => true, 'message' => 'Nouveau code Admin enregistré dans _paywak_saves/admin_auth.json (hors Git) !', 'adm_auth_hash' => $newAuthH));
    }

    if ($dirty) {
        $encAdm = @json_encode($world);
        if ($encAdm) { @ftruncate($fp, 0); @rewind($fp); @fwrite($fp, $encAdm); @fflush($fp); }
    }
    @flock($fp, LOCK_UN);
    @fclose($fp);

    $auditList = array();
    if (@file_exists($auditFile)) {
        $decA = @json_decode((string)@file_get_contents($auditFile), true);
        if (is_array($decA)) $auditList = $decA;
    }
    $statsObj = array();
    if (@file_exists($statsFile)) {
        $decS = @json_decode((string)@file_get_contents($statsFile), true);
        if (is_array($decS)) $statsObj = $decS;
    }
    pw_json_out(array(
        'ok'      => true,
        'message' => $adminMsg,
        'audit'   => $auditList,
        'stats'   => $statsObj
    ));
}

if ($act === 'register_or_login') {
    $rawName = isset($_REQUEST['name']) ? trim((string)$_REQUEST['name']) : '';
    $cleanName = preg_replace('/[^a-zA-Z0-9_\- ]/', '', $rawName);
    if ($cleanName === '' || strlen($cleanName) < 2) {
        @flock($fp, LOCK_UN); @fclose($fp);
        pw_json_out(array('ok' => false, 'error' => 'Choisissez un identifiant d\'agent (2 à 24 caractères).'));
    }
    if (strlen($cleanName) > 24) $cleanName = substr($cleanName, 0, 24);
    if (strlen($pin) < 3) {
        @flock($fp, LOCK_UN); @fclose($fp);
        pw_json_out(array('ok' => false, 'error' => 'Choisissez un mot de passe (3+ caractères) pour retrouver votre agent.'));
    }
    $camp = isset($_REQUEST['camp']) ? trim((string)$_REQUEST['camp']) : 'run';
    if (!in_array($camp, array('run', 'chargeback', 'marchand'))) $camp = 'run';
    $ico = isset($_REQUEST['ico']) ? trim((string)$_REQUEST['ico']) : '🛠️';
    $allowedIcos = array('🛠️','🛡️','📊','🤖','🏴‍☠️','🕵️','🛒','💼');
    if (!in_array($ico, $allowedIcos)) $ico = '🛠️';
    $motto = isset($_REQUEST['motto']) ? trim((string)$_REQUEST['motto']) : '';
    if (strlen($motto) > 65) $motto = substr($motto, 0, 65);
    $silStyle = isset($_REQUEST['sil_style']) ? trim((string)$_REQUEST['sil_style']) : 'aventurier';
    if (!in_array($silStyle, array('aventurier', 'guerriere', 'chevalier', 'mage'))) $silStyle = 'aventurier';

    $foundId = '';
    foreach ($world['players'] as $pid => $p) {
        if (strtolower($p['name']) === strtolower($cleanName)) {
            $foundId = $pid;
            break;
        }
    }

    if ($foundId !== '') {
        $existing = $world['players'][$foundId];
        if (!empty($existing['is_bot'])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Ce pseudo appartient déjà à une légende résidente de la Prod !'));
        }
        if ($existing['pin_hash'] !== $pinHash) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_append_audit($auditFile, 'AUTH_FAIL', $foundId, $existing['name'], ($existing['x']+1).','.($existing['y']+1), 'Mot de passe erroné');
            pw_json_out(array('ok' => false, 'error' => 'Agent déjà enregistré : mot de passe incorrect !'));
        }
        $myId = $foundId;
        $world['players'][$myId]['seen'] = time();
        if ($motto !== '') $world['players'][$myId]['motto'] = $motto;
        $dirty = true;
        pw_append_audit($auditFile, 'LOGIN', $myId, $existing['name'], ($existing['x']+1).','.($existing['y']+1), 'Reconnexion agent');
        $flashMsg = 'Connexion SSH établie : bon retour en Prod, ' . $existing['name'] . ' !';
    } else {
        $newId = 'u_' . substr(sha1(strtolower($cleanName) . '_' . microtime()), 0, 10);
        $spot = pw_find_free_spot($world, $camp);
        $defaultMotto = ($camp === 'run' ? 'Pas de MEP le vendredi !' : ($camp === 'chargeback' ? 'C\'est pour un ami en VPN !' : 'Où est mon auto-capture ?!'));
        $world['players'][$newId] = array(
            'id'             => $newId,
            'name'           => $cleanName,
            'pin_hash'       => $pinHash,
            'is_bot'         => false,
            'camp'           => $camp,
            'ico'            => $ico,
            'x'              => $spot[0],
            'y'              => $spot[1],
            'hp'             => 40,
            'max_hp'         => 40,
            'pa'             => 20,
            'last_pa'        => time(),
            'xp'             => 0,
            'lvl'            => 1,
            'gold'           => 12,
            'trust'          => 5,
            'payout_streak'  => 0,
            'lettrage_buff'  => false,
            'tx_created_ts'  => array(),
            'kills'          => 0,
            'deaths'         => 0,
            'weapon'         => 'pistolet_cb',
            'armor'          => 'tds2',
            'arm_head'       => '',
            'arm_torso'      => 'tds2',
            'arm_hands'      => '',
            'arm_feet'       => '',
            'heal_slot'      => 'rollback',
            'sil_style'      => $silStyle,
            'combat_history' => array(),
            'god_mode'       => false,
            'bag'            => array('rollback'),
            'motto'          => ($motto !== '' ? $motto : $defaultMotto),
            'seen'           => time()
        );
        $myId = $newId;
        $campLbl = ($camp === 'run' ? 'Gardiens du Run' : ($camp === 'chargeback' ? 'Syndicat du Chargeback' : 'Marchands Pressés'));
        pw_add_log($world, '🚀 Déploiement en Prod : ' . $ico . ' ' . $cleanName . ' rejoint la guilde « ' . $campLbl . ' » !', 'join');
        $dirty = true;
        pw_append_audit($auditFile, 'CREATE', $myId, $cleanName, ($spot[0]+1).','.($spot[1]+1), 'Création agent (' . $camp . ' ' . $ico . ')');
        $flashMsg = 'Bienvenue dans Donjons & Transactions v72, ' . $cleanName . ' ! (20 PA crédités, Confiance 5/10)';
    }
} elseif ($act !== 'state') {
    if ($myId === '' || !isset($world['players'][$myId]) || !empty($world['players'][$myId]['is_bot']) || $world['players'][$myId]['pin_hash'] !== $pinHash) {
        @flock($fp, LOCK_UN); @fclose($fp);
        pw_json_out(array('ok' => false, 'error' => 'Session expirée : reconnectez votre agent.'));
    }
    $me = &$world['players'][$myId];
    $me['seen'] = time();
    $now = time();

    if ($act === 'move') {
        $dx = isset($_REQUEST['dx']) ? (int)$_REQUEST['dx'] : 0;
        $dy = isset($_REQUEST['dy']) ? (int)$_REQUEST['dy'] : 0;
        if (abs($dx) > 1 || abs($dy) > 1 || ($dx === 0 && $dy === 0)) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Un seul nœud de déplacement à la fois.'));
        }
        $nx = (int)$me['x'] + $dx;
        $ny = (int)$me['y'] + $dy;
        if (pw_is_blocked_tile($world['map'], $nx, $ny)) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Route bloquée (Puits Timeout 504 ou Muraille PCI-DSS) !'));
        }
        foreach ($world['players'] as $op) {
            if ((int)$op['hp'] > 0 && (int)$op['x'] === $nx && (int)$op['y'] === $ny) {
                @flock($fp, LOCK_UN); @fclose($fp);
                pw_json_out(array('ok' => false, 'error' => 'Nœud occupé par ' . $op['name'] . ' : contournez ou attaquez hors zone sûre !'));
            }
        }
        $tile = (int)$world['map'][$ny][$nx];
        $hasMcBoots = (isset($me['arm_feet']) && $me['arm_feet'] === 'bottes_mc');
        $costPa = ($tile === 2 && !$hasMcBoots) ? 2 : 1;
        if ($activeEvId === 'black_friday') {
            $costPa += 1;
        }
        if ((int)$me['pa'] < $costPa) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Pas assez de PA (' . $costPa . ' PA requis' . ($activeEvId === 'black_friday' ? ' avec Rush Black Friday' : '') . ').'));
        }
        $me['pa'] = (int)$me['pa'] - $costPa;
        $me['x'] = $nx;
        $me['y'] = $ny;
        if ($tile === 6) {
            $flashMsg = 'Arrivée en Boutique Marchande (' . ($nx + 1) . ',' . ($ny + 1) . ') (−' . $costPa . ' PA) : vous pouvez créer une commande !';
        } elseif ($tile === 7) {
            $flashMsg = 'Arrivée sur la Route Acquéreur (' . ($nx + 1) . ',' . ($ny + 1) . ') (−' . $costPa . ' PA) : autorisation à 1 PA !';
        } elseif ($tile === 8) {
            $flashMsg = 'Arrivée au Coffre Settlement (' . ($nx + 1) . ',' . ($ny + 1) . ') (−' . $costPa . ' PA) : zone sûre pacifiée, prête pour Collecte & Payout !';
        } elseif ($tile === 2) {
            $flashMsg = 'Vous traversez du Legacy PHP 4 en (' . ($nx + 1) . ',' . ($ny + 1) . ') (−' . $costPa . ' PA' . ($hasMcBoots ? ' grâce aux Bottes Multi-Canal' : '') . ').';
        } else {
            $flashMsg = 'Routage vers (' . ($nx + 1) . ',' . ($ny + 1) . ') (−' . $costPa . ' PA).';
        }
        pw_stat_inc($statDeltas, 'actions', 'move', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        pw_tick_one_bot($world, $cat);
        $dirty = true;

    } elseif ($act === 'pickup') {
        $gk = $me['x'] . ',' . $me['y'];
        if (!isset($world['ground'][$gk])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Aucun artefact qui traîne sur ce nœud.'));
        }
        if ((int)$me['pa'] < 1) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Il faut 1 PA pour ramasser cet artefact.'));
        }
        if (count($me['bag']) >= 6) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Backlog plein (6 artefacts max) : équipez ou consommez un élément d\'abord !'));
        }
        $itemId = $world['ground'][$gk];
        unset($world['ground'][$gk]);
        $me['pa'] = (int)$me['pa'] - 1;
        $me['bag'][] = $itemId;
        $itName = isset($cat[$itemId]) ? $cat[$itemId]['name'] : $itemId;
        pw_add_log($world, '📦 ' . $me['name'] . ' récupère « ' . $itName . ' » oublié sur un serveur.', 'item');
        pw_spawn_random_ground_items($world, 1, $cat);
        pw_stat_inc($statDeltas, 'actions', 'pickup', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        $flashMsg = 'Artefact récupéré : ' . $itName . ' !';
        $dirty = true;

    } elseif ($act === 'dig') {
        if ((int)$me['pa'] < 2) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Il faut 2 PA pour fouiller les logs de prod.'));
        }
        $me['pa'] = (int)$me['pa'] - 2;
        $isBf = ((int)$world['map'][$me['y']][$me['x']] === 4);
        $roll = mt_rand(1, 100);
        if ($roll <= 45 && count($me['bag']) < 6) {
            $found = pw_pick_weighted_item_id($cat);
            $me['bag'][] = $found;
            $me['xp'] = (int)$me['xp'] + 4;
            $flashMsg = 'Grep fructueux dans /var/log ! Vous dénichez : ' . $cat[$found]['name'] . ' (+4 XP) !';
            pw_add_log($world, '🔍 ' . $me['name'] . ' fouille les vieux logs et exhume « ' . $cat[$found]['name'] . ' » !', 'item');
        } elseif ($roll <= 82) {
            $tok = mt_rand(4, 10) + ($isBf ? 6 : 0);
            $me['gold'] = (int)$me['gold'] + $tok;
            $me['xp'] = (int)$me['xp'] + 3;
            $flashMsg = 'Jackpot ! Vous débloquez un lot de transactions coincées en PENDING (+' . $tok . ' Tokens, +3 XP) !';
        } else {
            $bug = mt_rand(3, 6);
            $me['hp'] = max(1, (int)$me['hp'] - $bug);
            $flashMsg = 'Aïe ! Vous réveillez un batch oublié de 2012 qui disjoncte (−' . $bug . ' SLA) !';
            pw_add_log($world, '🐛 ' . $me['name'] . ' déclenche par erreur un vieux script batch de 2012 (−' . $bug . ' SLA) !', 'atk');
        }
        pw_stat_inc($statDeltas, 'actions', 'dig', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        pw_check_levelup($me, $world);
        $dirty = true;

    } elseif ($act === 'use_item') {
        $idx = isset($_REQUEST['idx']) ? (int)$_REQUEST['idx'] : -1;
        if (!isset($me['bag'][$idx])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Artefact introuvable dans le backlog.'));
        }
        $itId = $me['bag'][$idx];
        if (!isset($cat[$itId])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Artefact inconnu.'));
        }
        $it = $cat[$itId];
        if (($it['slot'] === 'weapon' || $it['slot'] === 'armor') && $activeEvId === 'freeze_mep') {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => '🧊 Gel des MEP actif : changement d\'arme ou d\'armure interdit pendant le change-freeze !'));
        }
        if ($it['slot'] === 'weapon') {
            $old = $me['weapon'];
            $me['weapon'] = $itId;
            array_splice($me['bag'], $idx, 1);
            if ($old !== '') $me['bag'][] = $old;
            $flashMsg = 'Outil offensif déployé : ' . $it['name'] . ' !';
            pw_stat_inc($statDeltas, 'items_used', $itId, 1);
            $dirty = true;
        } elseif ($it['slot'] === 'armor') {
            $bPart = isset($it['body']) ? $it['body'] : 'torso';
            $slotKey = 'arm_' . $bPart;
            if (!isset($me[$slotKey])) $slotKey = 'arm_torso';
            $old = isset($me[$slotKey]) ? $me[$slotKey] : '';
            $me[$slotKey] = $itId;
            /* Compatibilité lecture seule : armor reflète toujours arm_torso */
            $me['armor'] = $me['arm_torso'];
            array_splice($me['bag'], $idx, 1);
            if ($old !== '') $me['bag'][] = $old;
            $flashMsg = 'Équipement (' . strtoupper($bPart) . ') revêtu : ' . $it['name'] . ' !';
            pw_stat_inc($statDeltas, 'items_used', $itId, 1);
            $dirty = true;
        } elseif ($it['slot'] === 'consum') {
            if ((int)$it['pa'] === 0 && (int)$me['pa'] < 1) {
                @flock($fp, LOCK_UN); @fclose($fp);
                pw_json_out(array('ok' => false, 'error' => 'Il faut 1 PA pour exécuter ce soin/utilitaire.'));
            }
            if ((int)$it['pa'] === 0) $me['pa'] = (int)$me['pa'] - 1;
            if ((int)$it['hp'] > 0) $me['hp'] = min((int)$me['max_hp'], (int)$me['hp'] + (int)$it['hp']);
            if ((int)$it['pa'] > 0) $me['pa'] = min(200, (int)$me['pa'] + (int)$it['pa']);
            $extraNote = '';
            if ($itId === 'elixir_lettrage') {
                $me['lettrage_buff'] = true;
                $extraNote = ' (Votre prochain Payout réussira d\'office sans jet de d20 !)';
            }
            $me['heal_slot'] = $itId;
            array_splice($me['bag'], $idx, 1);
            pw_stat_inc($statDeltas, 'items_used', $itId, 1);
            $flashMsg = 'Soin / Utilitaire activé : « ' . $it['name'] . ' » !' . $extraNote;
            $dirty = true;
        } else {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Sélectionnez une cible sur la grille (≤ 3 cases) pour lancer cette grenade !'));
        }
        pw_stat_inc($statDeltas, 'actions', 'use_item', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);

    } elseif ($act === 'drop_item') {
        $idx = isset($_REQUEST['idx']) ? (int)$_REQUEST['idx'] : -1;
        $mode = isset($_REQUEST['mode']) ? trim((string)$_REQUEST['mode']) : 'recycle';
        if (!isset($me['bag'][$idx])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Artefact introuvable dans la besace.'));
        }
        $itId = $me['bag'][$idx];
        $itObj = isset($cat[$itId]) ? $cat[$itId] : array('name' => $itId, 'ico' => '📦', 'rarity' => 'commun');
        $itName = isset($itObj['name']) ? $itObj['name'] : $itId;
        $rar = isset($itObj['rarity']) ? $itObj['rarity'] : 'commun';

        if ($mode === 'ground') {
            $gk = $me['x'] . ',' . $me['y'];
            if (isset($world['ground'][$gk])) {
                @flock($fp, LOCK_UN); @fclose($fp);
                pw_json_out(array('ok' => false, 'error' => 'Il y a déjà un artefact au sol sur ce nœud : recyclez-le ou bougez d\'une case !'));
            }
            array_splice($me['bag'], $idx, 1);
            $world['ground'][$gk] = $itId;
            $flashMsg = '📤 « ' . $itName . ' » déposé au sol en (' . ($me['x'] + 1) . ',' . ($me['y'] + 1) . ') (0 PA).';
            pw_add_log($world, '📤 ' . $me['name'] . ' dépose « ' . $itName . ' » sur le nœud (' . ($me['x'] + 1) . ',' . ($me['y'] + 1) . ').', 'item');
            pw_stat_inc($statDeltas, 'actions', 'drop_ground', 1);
        } else {
            $scrapTok = 3;
            if ($rar === 'rare') $scrapTok = 5;
            elseif ($rar === 'epique') $scrapTok = 7;
            elseif ($rar === 'mythique') $scrapTok = 10;
            array_splice($me['bag'], $idx, 1);
            $me['gold'] = (int)$me['gold'] + $scrapTok;
            $flashMsg = '♻️ « ' . $itName . ' » recyclé au rebut IT : +' . $scrapTok . ' Tokens récupérés (0 PA) !';
            pw_stat_inc($statDeltas, 'actions', 'recycle_item', 1);
        }
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        $dirty = true;

    } elseif ($act === 'attack') {
        $targetId = isset($_REQUEST['target_id']) ? trim((string)$_REQUEST['target_id']) : '';
        $useGrenade = isset($_REQUEST['grenade']) && $_REQUEST['grenade'] === '1';
        if ($targetId === '' || $targetId === $myId || !isset($world['players'][$targetId])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Cible introuvable sur le cluster.'));
        }
        $tg = &$world['players'][$targetId];
        $myTile = (int)$world['map'][$me['y']][$me['x']];
        $tgTile = (int)$world['map'][$tg['y']][$tg['x']];
        if ($myTile === 8 || $tgTile === 8) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => '🏛️ Zone sûre du Coffre Settlement : aucun assaut ni grenade autorisé ici !'));
        }

        $dist = max(abs((int)$tg['x'] - (int)$me['x']), abs((int)$tg['y'] - (int)$me['y']));
        $mySt = pw_calc_stats($me, $cat);
        $tgSt = pw_calc_stats($tg, $cat);
        $friendlyFire = ($me['camp'] === $tg['camp'] && $me['camp'] !== 'marchand');

        if ($useGrenade) {
            /* Correctif v71.1 #1 : choix par item_id ou 1ère grenade slot='throw', lu AVANT array_splice */
            $reqItem = isset($_REQUEST['item_id']) ? trim((string)$_REQUEST['item_id']) : '';
            $gIdx = false;
            if ($reqItem !== '' && isset($cat[$reqItem]) && $cat[$reqItem]['slot'] === 'throw') {
                $gIdx = array_search($reqItem, $me['bag']);
            }
            if ($gIdx === false) {
                foreach ($me['bag'] as $bi => $bidItem) {
                    if (isset($cat[$bidItem]) && $cat[$bidItem]['slot'] === 'throw') {
                        $gIdx = $bi;
                        break;
                    }
                }
            }
            if ($gIdx === false) {
                @flock($fp, LOCK_UN); @fclose($fp);
                pw_json_out(array('ok' => false, 'error' => 'Aucune grenade (Chargeback / 504) dans votre backlog !'));
            }
            if ($dist > 3) {
                @flock($fp, LOCK_UN); @fclose($fp);
                pw_json_out(array('ok' => false, 'error' => 'Cible hors de portée de la grenade (max 3 cases).'));
            }
            if ((int)$me['pa'] < 2) {
                @flock($fp, LOCK_UN); @fclose($fp);
                pw_json_out(array('ok' => false, 'error' => 'Il faut 2 PA pour dégoupiller cette grenade.'));
            }
            $gItemUsed = $me['bag'][$gIdx];
            array_splice($me['bag'], $gIdx, 1);
            $me['pa'] = (int)$me['pa'] - 2;
            $baseG = isset($cat[$gItemUsed]['dmg']) ? (int)$cat[$gItemUsed]['dmg'] : 13;
            $dmg = max(2, (int)round($baseG - ($tgSt['def'] / 3.0)));
            $tg['hp'] = max(0, (int)$tg['hp'] - $dmg);
            $me['xp'] = (int)$me['xp'] + ($friendlyFire ? 0 : 10);
            $wpnTxt = ($gItemUsed === 'grenade_504')
                ? 'une Grenade à Fragmentation Timeout 504 🧨 (zéro réponse acquéreur)'
                : 'une Grenade de Chargeback Massif 💣 (frais de dossier inclus)';
            pw_stat_inc($statDeltas, 'items_used', $gItemUsed, 1);
        } else {
            if ($dist > $mySt['rng']) {
                @flock($fp, LOCK_UN); @fclose($fp);
                pw_json_out(array('ok' => false, 'error' => 'Cible trop éloignée (portée actuelle : ' . $mySt['rng'] . ' case(s)).'));
            }
            /* Correctif v71.1 #4 : malus WAF testé sur arm_torso === 'waf_ko' */
            $wafExtra = (isset($me['arm_torso']) && $me['arm_torso'] === 'waf_ko') ? 1 : 0;
            $needPa = 3 + $wafExtra;
            if ((int)$me['pa'] < $needPa) {
                @flock($fp, LOCK_UN); @fclose($fp);
                $wafErr = $wafExtra ? ' (+1 PA latence WAF)' : '';
                pw_json_out(array('ok' => false, 'error' => 'Il faut ' . $needPa . ' PA pour lancer un assaut' . $wafErr . ' !'));
            }
            $me['pa'] = (int)$me['pa'] - $needPa;

            $legacyDodge = ($tgTile === 2) ? 1 : 0;
            $crit = (mt_rand(1, 100) <= 18);
            $rawDmg = $mySt['atk'] - (int)floor(($tgSt['def'] + $legacyDodge) / 2) + mt_rand(-1, 3);
            if ($crit) $rawDmg = (int)round($rawDmg * 1.5) + 2;
            $dmg = max(2, $rawDmg);

            $selfFpNote = '';
            if ($me['weapon'] === 'scoring' && mt_rand(1, 100) <= 15) {
                $me['hp'] = max(1, (int)$me['hp'] - 2);
                $selfFpNote = ' (Faux positif : −2 SLA auto-infligés en bloquant un client VIP !)';
            }

            $tg['hp'] = max(0, (int)$tg['hp'] - $dmg);
            $me['xp'] = (int)$me['xp'] + ($friendlyFire ? 0 : 8);
            $wpnName = (!empty($me['weapon']) && isset($cat[$me['weapon']])) ? $cat[$me['weapon']]['name'] : 'un ticket Jira passif-agressif';
            $wpnTxt = ($crit ? 'un INCIDENT CRITIQUE P1 via ' : '') . $wpnName . $selfFpNote;
            if (!empty($me['weapon'])) pw_stat_inc($statDeltas, 'items_used', $me['weapon'], 1);
        }

        /* Correctif v71.1 #5 & Section 2.3 : Tir ami => 0 XP, −2 Confiance, message satirique */
        if ($friendlyFire) {
            $me['trust'] = max(0, (int)$me['trust'] - 2);
            $wpnTxt .= ' [TIR AMI EN PLEIN DAILY ! 0 XP, −2 Confiance]';
            pw_add_log($world, '🤦 [#incidents-prod] TIR AMI ! ' . $me['ico'] . ' ' . $me['name'] . ' sabote par erreur son collègue ' . $tg['name'] . ' (−' . $dmg . ' SLA, 0 XP, −2 Confiance, post-mortem gênant programmé) !', 'atk');
        } else {
            pw_add_log($world, '⚡ ' . $me['ico'] . ' ' . $me['name'] . ' inflige −' . $dmg . ' SLA à ' . $tg['ico'] . ' ' . $tg['name'] . ' avec ' . $wpnTxt . ' !', 'atk');
        }

        pw_push_combat_log($me, array(
            'kind'   => $useGrenade ? 'grenade' : 'hit',
            'title'  => ($useGrenade ? '💣 Grenade vs ' : '⚔️ Assaut vs ') . $tg['name'],
            'detail' => '−' . $dmg . ' SLA infligés (' . $wpnTxt . ') · Cible à ' . $tg['hp'] . '/' . $tg['max_hp'] . ' SLA'
        ));
        pw_push_combat_log($tg, array(
            'kind'   => 'hurt',
            'title'  => '🩸 Subi de ' . $me['name'],
            'detail' => '−' . $dmg . ' SLA reçus via ' . $wpnTxt . ' · Reste ' . $tg['hp'] . '/' . $tg['max_hp'] . ' SLA'
        ));
        $flashMsg = 'Impact confirmé : −' . $dmg . ' SLA sur ' . $tg['name'] . ($friendlyFire ? ' (Tir ami : 0 XP, −2 Confiance !)' : ' !');

        if ((int)$tg['hp'] <= 0) {
            $spot = pw_find_free_spot($world, $tg['camp']);
            $tg['hp'] = $tg['max_hp'];
            $tg['x'] = $spot[0];
            $tg['y'] = $spot[1];
            $tg['deaths'] = (int)$tg['deaths'] + 1;

            if ($friendlyFire) {
                /* Correctif v71.1 #5 : pas de butin, pas d'XP, pas de kill compté en tir ami */
                pw_push_combat_log($me, array(
                    'kind'   => 'ko',
                    'title'  => '🤦 KO Ami sur ' . $tg['name'],
                    'detail' => 'Même guilde : 0 Token, 0 XP, 0 Kill compté !'
                ));
                pw_add_log($world, '🚨 [#incidents-prod] OUPS ! ' . $me['name'] . ' envoie son propre allié ' . $tg['name'] . ' en Erreur 500 : 0 XP, 0 butin et un café à payer à toute l\'équipe !', 'kill');
                $flashMsg = 'KO en tir ami sur ' . $tg['name'] . ' : 0 Token, 0 XP et −2 Confiance !';
            } else {
                $lootTok = max(6, (int)floor((int)$tg['gold'] / 3) + 6);
                $tg['gold'] = max(0, (int)$tg['gold'] - (int)floor((int)$tg['gold'] / 3));
                $me['gold'] = (int)$me['gold'] + $lootTok;
                $me['kills'] = (int)$me['kills'] + 1;
                $me['xp'] = (int)$me['xp'] + 20;

                pw_push_combat_log($me, array(
                    'kind'   => 'ko',
                    'title'  => '💥 KO 500 sur ' . $tg['name'],
                    'detail' => '+' . $lootTok . ' Tokens & +20 XP récupérés !'
                ));
                pw_push_combat_log($tg, array(
                    'kind'   => 'ko',
                    'title'  => '💀 Panne 500 par ' . $me['name'],
                    'detail' => 'Failover automatique vers (' . ($tg['x']+1) . ',' . ($tg['y']+1) . ')'
                ));
                pw_add_log($world, '💥 ERREUR 500 FATALE ! ' . $me['name'] . ' fait tomber ' . $tg['name'] . ' en panne sèche (+' . $lootTok . ' Tokens, +20 XP) ! Failover automatique de ' . $tg['name'] . ' plus loin.', 'kill');
                $flashMsg = 'KO 500 ! Vous faites disjoncter ' . $tg['name'] . ' (+' . $lootTok . ' Tokens, +20 XP) !';
                pw_spawn_random_ground_items($world, 2, $cat);
            }
        }

        pw_stat_inc($statDeltas, 'actions', $useGrenade ? 'attack_grenade' : 'attack', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        pw_check_levelup($me, $world);
        pw_tick_one_bot($world, $cat);
        $dirty = true;

    /* ==================== ÉTAPE 2 : ACTIONS TRANSACTION QUEST v72 ==================== */
    } elseif ($act === 'tx_create') {
        $hereTile = (int)$world['map'][$me['y']][$me['x']];
        if ($hereTile !== 6) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Rendez-vous sur une tuile 🛒 Boutique (ex: (4,4), (17,4), (4,17) ou (17,17)) pour créer une commande !'));
        }
        if (pw_count_active_tx($world['tx'], $myId) >= 3) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Vous avez déjà 3 transactions ouvertes : finalisez ou remboursez-en une d\'abord !'));
        }
        if (pw_count_active_tx($world['tx'], '') >= 60) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'File Gateway saturée (60 transactions actives sur le cluster) : patientez un instant !'));
        }

        $costPa = ((int)$me['trust'] >= 8) ? 0 : 1;
        if (isset($me['arm_hands']) && $me['arm_hands'] === 'gants_hf') {
            $costPa = max(0, $costPa - 1);
        }
        if ((int)$me['pa'] < $costPa) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Il faut ' . $costPa . ' PA pour initier une transaction.'));
        }
        $me['pa'] = (int)$me['pa'] - $costPa;

        /* Fenêtre glissante 60 min des créations du joueur */
        $recentCreates = array();
        if (isset($me['tx_created_ts']) && is_array($me['tx_created_ts'])) {
            foreach ($me['tx_created_ts'] as $cts) {
                if (($now - (int)$cts) <= 3600) $recentCreates[] = (int)$cts;
            }
        }
        $recentCreates[] = $now;
        $me['tx_created_ts'] = $recentCreates;

        $merchants = array('Boutique Pixel', 'Marchand Nova', 'Atelier Néon', 'Comptoir Boréal', 'Maison Solis', 'Galeries Zéphyr', 'Bazar Quantique');
        $merchant = $merchants[mt_rand(0, count($merchants) - 1)];
        $amount = mt_rand(10, 60);
        if ($activeEvId === 'black_friday') {
            $amount = $amount * 2;
        }

        /* Calcul du score Sentinel (0..100) */
        $risk = mt_rand(8, 24);
        if ($amount > 40) $risk += 20;
        if ($hereTile === 4 || $activeEvId === 'black_friday') $risk += 10;
        if (count($recentCreates) > 2) $risk += 25;
        $nearestCbBotId = '';
        $nearestCbDist = 999;
        foreach ($world['players'] as $bpid => $bp) {
            if (!empty($bp['is_bot']) && $bp['camp'] === 'chargeback' && (int)$bp['hp'] > 0) {
                $bd = max(abs((int)$bp['x'] - (int)$me['x']), abs((int)$bp['y'] - (int)$me['y']));
                if ($bd < $nearestCbDist) {
                    $nearestCbDist = $bd;
                    $nearestCbBotId = $bpid;
                }
            }
        }
        if ($nearestCbDist <= 3) $risk += 30;
        if ($me['camp'] === 'marchand') $risk += 10;
        if ((int)$me['trust'] <= 2) $risk += 15;
        if (isset($me['arm_head']) && $me['arm_head'] === 'casque_dfp') $risk -= 20;
        $risk = max(0, min(100, $risk));

        $initStatus = 'created';
        $d20Need = 0;
        $threeDs = false;
        $reviewUntil = 0;
        $finAt = 0;
        $countedFinal = false;
        $sentinelNote = 'Accept Frictionless (prête pour autorisation)';

        if ($risk >= 90) {
            $initStatus = 'blocked';
            $finAt = $now;
            $countedFinal = true;
            pw_stat_inc($statDeltas, 'tx_final', 'blocked', 1);
            $botHitNote = '';
            if ($nearestCbBotId !== '' && isset($world['players'][$nearestCbBotId])) {
                $world['players'][$nearestCbBotId]['hp'] = max(1, (int)$world['players'][$nearestCbBotId]['hp'] - 5);
                $botHitNote = ' · Contre-mesure : −5 SLA sur ' . $world['players'][$nearestCbBotId]['name'] . ' !';
            }
            $sentinelNote = 'Bloquée net par Sentinel (score ' . $risk . ')' . $botHitNote;
        } elseif ($risk >= 75) {
            $initStatus = 'review';
            $reviewUntil = $now + 1800;
            $sentinelNote = 'Placée en Revue Manuelle pendant 30 min (score ' . $risk . ')';
        } elseif ($risk >= 55) {
            $initStatus = 'challenge';
            $d20Need = 10;
            $threeDs = true;
            $sentinelNote = 'Challenge 3-D Secure fort requis (d20 ≥ 10)';
        } elseif ($risk >= 30) {
            $initStatus = 'challenge';
            $d20Need = 6;
            $threeDs = false;
            $sentinelNote = 'Challenge d\'authentification requis (d20 ≥ 6)';
        }

        $txId = pw_generate_tx_id($world['tx']);
        $world['tx'][$txId] = array(
            'id'            => $txId,
            'owner'         => $myId,
            'merchant'      => $merchant,
            'amount'        => $amount,
            'status'        => $initStatus,
            'risk'          => $risk,
            'd20_need'      => $d20Need,
            'review_until'  => $reviewUntil,
            'created'       => $now,
            'finished_at'   => $finAt,
            'counted_final' => $countedFinal,
            'auth_at'       => 0,
            'expires_at'    => 0,
            'three_ds'      => $threeDs,
            'partial'       => false,
            'payout_failed' => false,
            'history'       => array(array('ts' => $now, 'to' => $initStatus))
        );

        pw_add_log(
            $world,
            '💳 [TX] ' . $me['ico'] . ' ' . $me['name'] . ' crée ' . $txId . ' chez « ' . $merchant . ' » (' . $amount . ' Tok., Sentinel ' . $risk . '/100) → ' . $sentinelNote,
            'tx_create',
            array(
                'actor'        => $myId,
                'guild'        => $me['camp'],
                'tx'           => $txId,
                'status_from'  => 'none',
                'status_to'    => $initStatus,
                'risk'         => $risk,
                'pa_cost'      => $costPa,
                'tokens_delta' => 0,
                'd20'          => 0
            )
        );
        $flashMsg = $txId . ' créée (' . $merchant . ', ' . $amount . ' Tok., Sentinel ' . $risk . ') : ' . $sentinelNote;
        pw_stat_inc($statDeltas, 'actions', 'tx_create', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        $dirty = true;

    } elseif ($act === 'tx_challenge') {
        $txId = isset($_REQUEST['tx_id']) ? trim((string)$_REQUEST['tx_id']) : '';
        if ($txId === '' || !isset($world['tx'][$txId]) || $world['tx'][$txId]['owner'] !== $myId) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Transaction introuvable pour votre agent.'));
        }
        $tx = $world['tx'][$txId];
        if ($tx['status'] !== 'challenge') {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Cette transaction n\'attend pas de challenge 3-D Secure.'));
        }
        if ((int)$me['pa'] < 1) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Il faut 1 PA pour passer le défi d\'authentification.'));
        }
        $me['pa'] = (int)$me['pa'] - 1;
        $need = !empty($tx['three_ds']) ? 10 : (!empty($tx['d20_need']) ? (int)$tx['d20_need'] : 6);
        $d20 = mt_rand(1, 20);

        if ($d20 >= $need) {
            $tx['status'] = 'created';
            $tx['history'][] = array('ts' => $now, 'to' => 'created_challenge_ok', 'd20' => $d20);
            $world['tx'][$txId] = $tx;
            $flashMsg = '🔐 Authentification réussie pour ' . $txId . ' (d20 = ' . $d20 . ' ≥ ' . $need . ') : prête à être autorisée !';
            pw_add_log(
                $world,
                '🔐 [3-DS] ' . $me['name'] . ' valide le challenge de ' . $txId . ' (d20 = ' . $d20 . '/' . $need . ') : le SMS OTP n\'est même pas arrivé en retard !',
                'auth',
                array(
                    'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                    'status_from' => 'challenge', 'status_to' => 'created',
                    'risk' => (int)$tx['risk'], 'pa_cost' => 1, 'tokens_delta' => 0, 'd20' => $d20
                )
            );
        } else {
            $tx['status'] = 'blocked';
            $tx['finished_at'] = $now;
            $tx['counted_final'] = true;
            $tx['history'][] = array('ts' => $now, 'to' => 'blocked_challenge_ko', 'd20' => $d20);
            $world['tx'][$txId] = $tx;
            pw_stat_inc($statDeltas, 'tx_final', 'blocked', 1);
            $flashMsg = '❌ Échec 3-D Secure sur ' . $txId . ' (d20 = ' . $d20 . ' < ' . $need . ') : panier abandonné par le client !';
            pw_add_log(
                $world,
                '📱 [#incidents-prod] Abandon 3-DS sur ' . $txId . ' (d20 = ' . $d20 . ' < ' . $need . ') : le client a fermé l\'application bancaire en voulant faire une capture d\'écran.',
                'auth',
                array(
                    'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                    'status_from' => 'challenge', 'status_to' => 'blocked',
                    'risk' => (int)$tx['risk'], 'pa_cost' => 1, 'tokens_delta' => 0, 'd20' => $d20
                )
            );
        }
        pw_stat_inc($statDeltas, 'actions', 'tx_challenge', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        $dirty = true;

    } elseif ($act === 'tx_auth') {
        $txId = isset($_REQUEST['tx_id']) ? trim((string)$_REQUEST['tx_id']) : '';
        if ($txId === '' || !isset($world['tx'][$txId]) || $world['tx'][$txId]['owner'] !== $myId) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Transaction introuvable.'));
        }
        $tx = $world['tx'][$txId];
        if ($tx['status'] !== 'created') {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Cette transaction ne peut pas être autorisée dans son statut actuel (' . $tx['status'] . ').'));
        }
        $hereTile = (int)$world['map'][$me['y']][$me['x']];
        $hereCoord = $me['x'] . ',' . $me['y'];
        if ($hereTile === 7 && $activeEvId === 'no_route' && isset($world['event']['closed_tile']) && $world['event']['closed_tile'] === $hereCoord) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => '🏦 No Route to Acquirer : cette Route Acquéreur est temporairement coupée ! Déplacez-vous d\'une case ou utilisez l\'autre route.'));
        }
        $costPa = ($hereTile === 7) ? 1 : 2;
        if ((int)$me['pa'] < $costPa) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Il faut ' . $costPa . ' PA pour demander l\'autorisation acquéreur.'));
        }
        $me['pa'] = (int)$me['pa'] - $costPa;

        $d20 = 0;
        $authOk = true;
        $retrySaved = false;
        if ($activeEvId === 'refusals_spike') {
            $d20 = mt_rand(1, 20);
            if ($d20 < 9) {
                $authOk = false;
                if ($me['weapon'] === 'arc_retry') {
                    $retryD20 = mt_rand(1, 20);
                    if ($retryD20 >= 12) {
                        $authOk = true;
                        $retrySaved = true;
                        $d20 = $retryD20;
                        pw_stat_inc($statDeltas, 'items_used', 'arc_retry', 1);
                    }
                }
            }
        }

        if ($authOk) {
            $tx['status'] = 'authorized';
            $tx['auth_at'] = $now;
            $tx['expires_at'] = $now + 7200;
            $tx['history'][] = array('ts' => $now, 'to' => 'authorized', 'd20' => $d20);
            $world['tx'][$txId] = $tx;
            $retryTxt = $retrySaved ? ' (Sauvée in extremis par l\'Arc des Retries sur d20 = ' . $d20 . ' !)' : '';
            $flashMsg = '✅ Autorisation accordée pour ' . $txId . ' (−' . $costPa . ' PA) : vous avez 2 h pour capturer !' . $retryTxt;
            pw_add_log(
                $world,
                '🏦 [AUTH] Acquéreur Zéphyr autorise ' . $txId . ' pour ' . $me['name'] . ' (' . $tx['amount'] . ' Tok., fenêtre de capture 2 h)' . $retryTxt,
                'auth',
                array(
                    'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                    'status_from' => 'created', 'status_to' => 'authorized',
                    'risk' => (int)$tx['risk'], 'pa_cost' => $costPa, 'tokens_delta' => 0, 'd20' => $d20
                )
            );
        } else {
            $flashMsg = '📉 Refus acquéreur sur ' . $txId . ' (Pic de refus : d20 = ' . $d20 . ' < 9) — la commande reste ouverte pour retenter !';
            pw_add_log(
                $world,
                '📉 [#incidents-prod] Code 05 Do Not Honor sur ' . $txId . ' de ' . $me['name'] . ' (d20 = ' . $d20 . ' < 9 pendant le pic de refus) !',
                'auth',
                array(
                    'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                    'status_from' => 'created', 'status_to' => 'created',
                    'risk' => (int)$tx['risk'], 'pa_cost' => $costPa, 'tokens_delta' => 0, 'd20' => $d20
                )
            );
        }
        pw_stat_inc($statDeltas, 'actions', 'tx_auth', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        $dirty = true;

    } elseif ($act === 'tx_capture') {
        $txId = isset($_REQUEST['tx_id']) ? trim((string)$_REQUEST['tx_id']) : '';
        $isPartial = isset($_REQUEST['partial']) && (int)$_REQUEST['partial'] === 1;
        if ($txId === '' || !isset($world['tx'][$txId]) || $world['tx'][$txId]['owner'] !== $myId) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Transaction introuvable.'));
        }
        $tx = $world['tx'][$txId];
        if ($tx['status'] !== 'authorized') {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Seule une transaction autorisée peut être capturée.'));
        }
        if (!empty($tx['expires_at']) && $now > (int)$tx['expires_at']) {
            $tx['status'] = 'expired';
            $tx['finished_at'] = $now;
            $tx['counted_final'] = true;
            $world['tx'][$txId] = $tx;
            $me['trust'] = max(0, (int)$me['trust'] - 1);
            pw_stat_inc($statDeltas, 'tx_final', 'expired', 1);
            pw_add_log(
                $world,
                '⏰ [#incidents-prod] Trop tard ! L\'autorisation de ' . $txId . ' vient d\'expirer juste avant le clic de capture (−1 Confiance).',
                'expired',
                array(
                    'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                    'status_from' => 'authorized', 'status_to' => 'expired',
                    'risk' => (int)$tx['risk'], 'pa_cost' => 0, 'tokens_delta' => 0, 'd20' => 0
                )
            );
            $flashMsg = 'Trop tard : l\'autorisation ' . $txId . ' a expiré (−1 Confiance) !';
            $dirty = true;
        } else {
            $costPa = (isset($me['arm_hands']) && $me['arm_hands'] === 'gants_hf') ? 0 : 1;
            if ((int)$me['pa'] < $costPa) {
                @flock($fp, LOCK_UN); @fclose($fp);
                pw_json_out(array('ok' => false, 'error' => 'Il faut ' . $costPa . ' PA pour capturer la transaction.'));
            }
            $me['pa'] = (int)$me['pa'] - $costPa;
            $whNote = '';
            if ($activeEvId === 'webhooks_late' && mt_rand(1, 100) <= 20) {
                if ($me['weapon'] === 'lame_idem') {
                    $whNote = ' · 🗡️ Lame d\'Idempotence : double capture évitée !';
                    pw_stat_inc($statDeltas, 'items_used', 'lame_idem', 1);
                } else {
                    $extra = ((int)$me['pa'] > 0) ? 1 : 0;
                    $me['pa'] = max(0, (int)$me['pa'] - 1);
                    $costPa += $extra;
                    $whNote = ' · ⚠️ Webhook tardif rejoué : double capture rattrapée (−1 PA) !';
                }
            }
            if ($isPartial) {
                $tx['partial'] = true;
                $tx['amount'] = max(1, (int)round((int)$tx['amount'] * 0.60));
            }
            $tx['status'] = 'captured';
            $tx['history'][] = array('ts' => $now, 'to' => 'captured', 'partial' => $isPartial);
            $world['tx'][$txId] = $tx;
            $flashMsg = '💰 Capture ' . ($isPartial ? 'partielle (60%)' : 'totale') . ' validée sur ' . $txId . ' (' . $tx['amount'] . ' Tok.) : direction le Coffre Settlement (10,10) !' . $whNote;
            pw_add_log(
                $world,
                '💰 [CAPTURE] ' . $me['name'] . ' capture ' . ($isPartial ? 'partiellement ' : '') . $txId . ' (' . $tx['amount'] . ' Tok.) chez ' . $tx['merchant'] . $whNote,
                'capture',
                array(
                    'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                    'status_from' => 'authorized', 'status_to' => 'captured',
                    'risk' => (int)$tx['risk'], 'pa_cost' => $costPa, 'tokens_delta' => 0, 'd20' => 0
                )
            );
            pw_stat_inc($statDeltas, 'actions', 'tx_capture', 1);
            pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
            $dirty = true;
        }

    } elseif ($act === 'tx_collect') {
        $txId = isset($_REQUEST['tx_id']) ? trim((string)$_REQUEST['tx_id']) : '';
        if ($txId === '' || !isset($world['tx'][$txId]) || $world['tx'][$txId]['owner'] !== $myId) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Transaction introuvable.'));
        }
        if ((int)$world['map'][$me['y']][$me['x']] !== 8) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Rendez-vous sur le 🏛️ Coffre Settlement en (10,10) pour collecter les fonds !'));
        }
        $tx = $world['tx'][$txId];
        if ($tx['status'] !== 'captured') {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'La transaction doit être capturée avant la collecte.'));
        }
        if ((int)$me['pa'] < 1) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Il faut 1 PA pour lancer la collecte au Coffre Settlement.'));
        }
        $me['pa'] = (int)$me['pa'] - 1;
        $tx['status'] = 'collected';
        $tx['history'][] = array('ts' => $now, 'to' => 'collected');
        $world['tx'][$txId] = $tx;
        $flashMsg = '🏛️ Fonds collectés pour ' . $txId . ' (' . $tx['amount'] . ' Tok.) : lancez maintenant le Payout (réconciliation d20 ≥ 8) !';
        pw_add_log(
            $world,
            '🏛️ [SETTLEMENT] ' . $me['name'] . ' collecte les fonds de ' . $txId . ' (' . $tx['amount'] . ' Tok.) au Coffre Settlement.',
            'capture',
            array(
                'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                'status_from' => 'captured', 'status_to' => 'collected',
                'risk' => (int)$tx['risk'], 'pa_cost' => 1, 'tokens_delta' => 0, 'd20' => 0
            )
        );
        pw_stat_inc($statDeltas, 'actions', 'tx_collect', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        $dirty = true;

    } elseif ($act === 'tx_payout') {
        $txId = isset($_REQUEST['tx_id']) ? trim((string)$_REQUEST['tx_id']) : '';
        if ($txId === '' || !isset($world['tx'][$txId]) || $world['tx'][$txId]['owner'] !== $myId) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Transaction introuvable.'));
        }
        if ((int)$world['map'][$me['y']][$me['x']] !== 8) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Restez sur le 🏛️ Coffre Settlement en (10,10) pour déclencher le Payout !'));
        }
        if ($activeEvId === 'reco_missing') {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => '📂 Alerte Fichier de Réconciliation Absent : Payout temporairement bloqué par la météo de prod !'));
        }
        $tx = $world['tx'][$txId];
        if ($tx['status'] !== 'collected') {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'La transaction doit être collectée (collected) avant le Payout.'));
        }
        if ((int)$me['pa'] < 2) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Il faut 2 PA pour réconcilier et virer le Payout.'));
        }
        $me['pa'] = (int)$me['pa'] - 2;

        $usedElixir = false;
        if (!empty($me['lettrage_buff'])) {
            $me['lettrage_buff'] = false;
            $d20 = 20;
            $recoOk = true;
            $usedElixir = true;
        } else {
            $d20 = mt_rand(1, 20);
            $recoOk = ($d20 >= 8);
        }

        if ($recoOk) {
            $gain = (int)$tx['amount'];
            $tx['status'] = 'paid_out';
            $tx['finished_at'] = $now;
            $tx['counted_final'] = true;
            $tx['history'][] = array('ts' => $now, 'to' => 'paid_out', 'd20' => $d20);
            $world['tx'][$txId] = $tx;

            $me['gold'] = (int)$me['gold'] + $gain;
            $me['xp'] = (int)$me['xp'] + 15;
            $trustNote = '';
            if (empty($tx['payout_failed'])) {
                $me['payout_streak'] = (int)$me['payout_streak'] + 1;
                if ((int)$me['payout_streak'] >= 3) {
                    $me['payout_streak'] = 0;
                    $me['trust'] = min(10, (int)$me['trust'] + 1);
                    $trustNote = ' · 🤝 Série sans faute : +1 Confiance !';
                }
            }
            pw_check_levelup($me, $world);
            pw_stat_inc($statDeltas, 'tx_final', 'paid_out', 1);

            $elxNote = $usedElixir ? ' (Élixir de Lettrage : lettré d\'office !)' : ' (d20 = ' . $d20 . ' ≥ 8)';
            $flashMsg = '🎉 Payout validé sur ' . $txId . ' : +' . $gain . ' Tokens et +15 XP !' . $elxNote . $trustNote;
            pw_add_log(
                $world,
                '💸 [PAYOUT] Réconciliation impeccable de ' . $me['name'] . ' sur ' . $txId . $elxNote . ' : +' . $gain . ' Tokens virés à ' . $tx['merchant'] . ' (+15 XP)' . $trustNote,
                'payout',
                array(
                    'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                    'status_from' => 'collected', 'status_to' => 'paid_out',
                    'risk' => (int)$tx['risk'], 'pa_cost' => 2, 'tokens_delta' => $gain, 'd20' => $d20
                )
            );
        } else {
            $tx['payout_failed'] = true;
            $me['payout_streak'] = 0;
            $world['tx'][$txId] = $tx;
            $flashMsg = '📊 Échec de réconciliation sur ' . $txId . ' (d20 = ' . $d20 . ' < 8) : « Écart de 0,02 €, personne ne sort ! » (Retentez quand vous voulez)';
            pw_add_log(
                $world,
                '📊 [#incidents-prod] Blocage lettrage sur ' . $txId . ' de ' . $me['name'] . ' (d20 = ' . $d20 . ' < 8) : « Écart de 0,02 €, personne ne sort de la salle ! »',
                'payout',
                array(
                    'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                    'status_from' => 'collected', 'status_to' => 'collected',
                    'risk' => (int)$tx['risk'], 'pa_cost' => 2, 'tokens_delta' => 0, 'd20' => $d20
                )
            );
        }
        pw_stat_inc($statDeltas, 'actions', 'tx_payout', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);
        $dirty = true;

    } elseif ($act === 'tx_refund') {
        $txId = isset($_REQUEST['tx_id']) ? trim((string)$_REQUEST['tx_id']) : '';
        if ($txId === '' || !isset($world['tx'][$txId]) || $world['tx'][$txId]['owner'] !== $myId) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Transaction introuvable.'));
        }
        $tx = $world['tx'][$txId];
        if (!in_array($tx['status'], array('captured', 'collected'))) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Le remboursement n\'est possible qu\'après la capture (statut captured ou collected).'));
        }
        if ((int)$me['pa'] < 1) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Il faut 1 PA pour émettre le remboursement.'));
        }
        $prevSt = $tx['status'];
        $me['pa'] = (int)$me['pa'] - 1;
        $fee = max(1, (int)round((int)$tx['amount'] * 0.20));
        $actualCost = min((int)$me['gold'], $fee);
        $me['gold'] = (int)$me['gold'] - $actualCost;
        $me['trust'] = min(10, (int)$me['trust'] + 1);

        $tx['status'] = 'refunded';
        $tx['finished_at'] = $now;
        $tx['counted_final'] = true;
        $tx['history'][] = array('ts' => $now, 'to' => 'refunded');
        $world['tx'][$txId] = $tx;
        pw_stat_inc($statDeltas, 'tx_final', 'refunded', 1);
        pw_stat_inc($statDeltas, 'actions', 'tx_refund', 1);
        pw_stat_inc($statDeltas, 'guilds', $me['camp'], 1);

        $flashMsg = '↩️ Remboursement émis sur ' . $txId . ' (−' . $actualCost . ' Tok. de frais [20%], +1 Confiance → ' . $me['trust'] . '/10) !';
        pw_add_log(
            $world,
            '↩️ [REFUND] ' . $me['name'] . ' rembourse proprement ' . $txId . ' chez ' . $tx['merchant'] . ' (−20 % frais, +1 Confiance client, chargeback évité) !',
            'refund',
            array(
                'actor' => $myId, 'guild' => $me['camp'], 'tx' => $txId,
                'status_from' => $prevSt, 'status_to' => 'refunded',
                'risk' => (int)$tx['risk'], 'pa_cost' => 1, 'tokens_delta' => -$actualCost, 'd20' => 0
            )
        );
        $dirty = true;

    } elseif ($act === 'shout') {
        $msg = isset($_REQUEST['msg']) ? trim((string)$_REQUEST['msg']) : '';
        $msg = strip_tags($msg);
        if ($msg === '') {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Écrivez un message avant de poster sur #incidents-prod !'));
        }
        if (strlen($msg) > 120) $msg = substr($msg, 0, 120);
        $me['motto'] = substr($msg, 0, 65);
        pw_add_log($world, '💬 ' . $me['ico'] . ' ' . $me['name'] . ' : « ' . $msg . ' »', 'chat');
        pw_stat_inc($statDeltas, 'actions', 'shout', 1);
        $flashMsg = 'Message posté dans #incidents-prod !';
        $dirty = true;

    } elseif ($act === 'set_silhouette') {
        $ss = isset($_REQUEST['sil_style']) ? trim((string)$_REQUEST['sil_style']) : 'aventurier';
        if (!in_array($ss, array('aventurier', 'guerriere', 'chevalier', 'mage'))) $ss = 'aventurier';
        $me['sil_style'] = $ss;
        $flashMsg = 'Silhouette mise à jour : ' . $ss . ' !';
        $dirty = true;

    } elseif ($act === 'roll_d20') {
        $mode = isset($_REQUEST['roll_mode']) ? trim((string)$_REQUEST['roll_mode']) : 'attaque';
        $d20 = mt_rand(1, 20);
        $mySt = pw_calc_stats($me, $cat);
        if ($mode === 'defense') {
            $mod = (int)$mySt['def'];
            $modeLbl = 'Jet de Sauvegarde Pare-Feu (DEF)';
        } elseif ($mode === 'initiative') {
            $mod = (int)$me['lvl'];
            $modeLbl = 'Jet d\'Initiative Prod (Grade)';
        } else {
            $mod = (int)floor($mySt['atk'] / 2);
            $modeLbl = 'Jet d\'Attaque (½ ATQ)';
        }
        $total = $d20 + $mod;
        $natTag = '';
        if ($d20 === 20) $natTag = ' 🌟 CRITIQUE NAT 20 !';
        elseif ($d20 === 1) $natTag = ' 💀 FUMBLE NAT 1 (erreur de syntaxe) !';

        pw_push_combat_log($me, array(
            'kind'   => 'dice',
            'title'  => '🎲 d20 = ' . $d20 . ' (Total ' . $total . ')' . $natTag,
            'detail' => $modeLbl . ' · Modificateur +' . $mod
        ));
        pw_add_log($world, '🎲 ' . $me['ico'] . ' ' . $me['name'] . ' lance un d20 (' . $modeLbl . ') : ' . $d20 . ' + ' . $mod . ' = ' . $total . $natTag, 'lvl');
        pw_stat_inc($statDeltas, 'actions', 'roll_d20', 1);
        $flashMsg = '🎲 Jet de dé d20 : ' . $d20 . ' + ' . $mod . ' = ' . $total . $natTag;
        $dirty = true;

    } elseif ($act === 'buy_shop') {
        $itemId = isset($_REQUEST['item_id']) ? trim((string)$_REQUEST['item_id']) : '';
        $prices = pw_shop_prices();
        if (!isset($prices[$itemId]) || !isset($cat[$itemId])) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Module indisponible au Distributeur IT.'));
        }
        if (count($me['bag']) >= 6) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Backlog plein (6 emplacements max).'));
        }
        $pr = (int)$prices[$itemId];
        if ((int)$me['gold'] < $pr) {
            @flock($fp, LOCK_UN); @fclose($fp);
            pw_json_out(array('ok' => false, 'error' => 'Pas assez de Tokens (' . $pr . ' Tokens requis).'));
        }
        $me['gold'] = (int)$me['gold'] - $pr;
        $me['bag'][] = $itemId;
        pw_stat_inc($statDeltas, 'actions', 'buy_shop', 1);
        pw_stat_inc($statDeltas, 'items_used', 'buy_' . $itemId, 1);
        $flashMsg = 'Commandé au Distributeur IT : ' . $cat[$itemId]['name'] . ' (−' . $pr . ' Tokens) !';
        $dirty = true;
    }
}

if ($dirty && isset($world['players'][$myId]) && !empty($world['players'][$myId]['god_mode'])) {
    $world['players'][$myId]['pa'] = $MAX_PA;
    $world['players'][$myId]['hp'] = (int)$world['players'][$myId]['max_hp'];
    $world['players'][$myId]['last_pa'] = time();
}
if ($dirty && $act !== 'register_or_login' && $act !== 'state' && isset($world['players'][$myId])) {
    $ap = $world['players'][$myId];
    pw_append_audit($auditFile, strtoupper($act), $myId, $ap['name'], ($ap['x']+1).','.($ap['y']+1), $flashMsg);
}
if ($dirty) {
    $encoded = function_exists('json_encode') ? @json_encode($world) : '';
    if ($encoded !== '' && $encoded !== false) {
        @ftruncate($fp, 0);
        @rewind($fp);
        @fwrite($fp, $encoded);
        @fflush($fp);
    }
}

@flock($fp, LOCK_UN);
@fclose($fp);

if (count($statDeltas) > 0) {
    pw_flush_stats($statsFile, $statDeltas);
}

$resp = pw_public_state($world, $myId, $cat, $MAX_PA, $PA_REGEN_SEC, $isAdminVerified, $PW_ADM_CFG['auth_hash']);
$resp['my_id'] = $myId;
if ($flashMsg !== '') $resp['flash'] = $flashMsg;
pw_json_out($resp);
?>
