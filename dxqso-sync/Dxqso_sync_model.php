<?php

/*
 * DxQSO Sync for Cloudlog, as a plugin: two-way sync with DxQSO (https://dxqso.org,
 * API: https://dxqso.org/api). No Cloudlog files are changed.
 *
 * Each Cloudlog station location that has a DxQSO key is kept in step with DxQSO:
 *   - upload:   QSOs not yet sent and QSOs edited since. An edited QSO is sent WITH its
 *               DxQSO id, so DxQSO updates it instead of adding another. A QSO typed in
 *               (or logged through the API) is sent the moment it is saved; ADIF imports
 *               wait for the next upload.
 *   - download: everything changed on DxQSO since the last download (qso_since). A known id
 *               updates the local QSO, an unknown one is matched by call/time/band/mode or
 *               imported, and a deletion on DxQSO deletes the local QSO.
 *   - deletes:  a synced QSO deleted here (Cloudlog 3.1+, qso.action.before_delete) is queued
 *               and sent to DxQSO with the next upload, at once for a real-time location. A
 *               delete Cloudlog does not announce (an older Cloudlog, or a whole station
 *               location deleted) is spotted afterwards, because its mapping row is left
 *               without a QSO, and sent only when the operator confirms it on the DxQSO Sync page.
 *   - schedule: Cloudlog 3.1+ runs uploads and downloads with its plugin cron job
 *               (cron.action.run); Sync now runs them at any time.
 *
 * Tables, created on first use (ensure_schema):
 *   dxqso_station          station location -> DxQSO key, switches, how far downloads have got,
 *                          whether older QRZ confirmations have been fetched
 *   dxqso_qso              QSO -> station, DxQSO id and upload status (N new, Y sent,
 *                          M changed since, R rejected). A QSO with no row has never been sent.
 *   dxqso_pending_deletes  deletes waiting for DxQSO to be reachable
 */
class Dxqso_sync_model extends CI_Model {

	// Filled in when the plugin zip is built (scripts/build-plugin-zip.sh); $config['dxqso_vendor_token']
	// overrides it. The vendor token names the app, it is not a secret: access rests on the
	// operator's own station token or account key.
	const BUILT_IN_VENDOR_TOKEN = '';

	const UPLOAD_BATCH = 500;          // DxQSO accepts up to 2000 per request
	const DELETE_BATCH = 1000;         // DxQSO accepts up to 2000 per request
	const DOWNLOAD_OVERLAP = 120;      // seconds re-read on each download, for clock skew

	// Shared by every copy of the plugin in this request (Cloudlog builds one for the hooks and
	// another for the page): while a download imports a QSO, the save hook must not send it
	// back, and it hands the new QSO's id to the download instead.
	public static $downloading = false;
	public static $last_saved_id = 0;

	private $columns = null;
	private static $schema_ready = false;
	private $station_cache = array();

	/* ── Settings ─────────────────────────────────────────────────────────────────── */

	function api_url() {
		return rtrim($this->config->item('dxqso_api_url') ?: 'https://api.dxqso.net', '/');
	}

	function vendor_token() {
		return (string) ($this->config->item('dxqso_vendor_token') ?: self::BUILT_IN_VENDOR_TOKEN);
	}

	/* Station locations that sync, all or one. dxqso_realtime -1 = disabled. */
	function stations($station_id = null) {
		$this->ensure_schema();
		$this->db->select('sp.station_id, sp.station_profile_name, sp.station_callsign, sp.user_id,' .
			' ds.station_token as dxqso_station_token, ds.realtime as dxqso_realtime,' .
			' ds.download as dxqso_download, ds.synced_until as dxqso_synced_until, ds.qrz_fetched as dxqso_qrz_fetched', false);
		$this->db->from('dxqso_station ds');
		$this->db->join('station_profile sp', 'sp.station_id = ds.station_id');
		$this->db->where("ds.station_token <> ''", null, false);
		$this->db->where('ds.realtime >=', 0);
		if ($station_id !== null) {
			$this->db->where('ds.station_id', $station_id);
		}
		return $this->db->get()->result();
	}

	function station($station_id) {
		$rows = $this->stations($station_id);
		return $rows ? $rows[0] : null;
	}

	function disable_station($station_id, $reason) {
		$this->db->where('station_id', $station_id)->update('dxqso_station', array('realtime' => -1));
		log_message('error', 'DxQSO sync disabled for station_id ' . $station_id . ': ' . $reason);
	}

	/* ── Settings page ─────────────────────────────────────────────────────────────── */

	/* The user's station locations with their DxQSO settings and counts (settings page). */
	function user_locations($user_id) {
		$this->ensure_schema();
		$table = $this->config->item('table_name');
		return $this->db->query(
			'select sp.station_id, sp.station_profile_name, sp.station_callsign, sp.station_gridsquare,' .
			' coalesce(ds.station_token, "") as station_token, coalesce(ds.realtime, 1) as realtime,' .
			' coalesce(ds.download, 1) as download, ds.synced_until,' .
			' (select count(*) from ' . $table . ' q left join dxqso_qso x on x.qso_key = q.COL_PRIMARY_KEY' .
			'   where q.station_id = sp.station_id and (x.qso_key is null or x.status in ("N", "M"))) as waiting,' .
			' (select count(*) from ' . $table . ' q join dxqso_qso x on x.qso_key = q.COL_PRIMARY_KEY' .
			'   where q.station_id = sp.station_id and x.status = "Y") as synced,' .
			' (select count(*) from ' . $table . ' q join dxqso_qso x on x.qso_key = q.COL_PRIMARY_KEY' .
			'   where q.station_id = sp.station_id and x.status = "R") as rejected,' .
			' (select count(*) from dxqso_qso x left join ' . $table . ' q on q.COL_PRIMARY_KEY = x.qso_key' .
			'   where x.station_id = sp.station_id and q.COL_PRIMARY_KEY is null and x.qso_id is not null) as deleted_here' .
			' from station_profile sp left join dxqso_station ds on ds.station_id = sp.station_id' .
			' where sp.user_id = ? order by sp.station_profile_name', array($user_id))->result();
	}

	/*
	 * What a key is, for the settings page: read from its own claims, never verified here
	 * (DxQSO does that). Ends with the key's last 6 characters, as DxQSO's Stations page
	 * lists keys, so the two can be matched by eye.
	 */
	function describe_key($token) {
		$token = trim((string) $token);
		if ($token === '') {
			return '';
		}
		$parts = explode('.', $token);
		$claims = (count($parts) === 3) ? json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
		$end = '…' . substr($token, -6);
		if (!is_array($claims)) {
			return sprintf("Not a DxQSO key (%s)", $end);
		}
		$expires = isset($claims['exp']) ? gmdate('Y-m-d', (int) $claims['exp']) : '?';
		if (($claims['token_type'] ?? '') === 'account') {
			// Every account key covers every callsign on the account.
			return sprintf("Account key, %s, every callsign, expires %s (%s)",
				(($claims['scope'] ?? '') === 'account_read') ? "read-only" : "read-write", $expires, $end);
		}
		return sprintf("Station token, expires %s (%s)", $expires, $end);
	}

	/* Settings and queued deletes of station locations that no longer exist. */
	function purge_orphans() {
		$this->ensure_schema();
		foreach (array('dxqso_station', 'dxqso_pending_deletes') as $t) {
			$this->db->query('delete d from ' . $t . ' d left join station_profile sp on sp.station_id = d.station_id' .
				' where sp.station_id is null');
		}
	}

	/*
	 * Save one location's settings. An empty key stops syncing it (its QSOs keep their DxQSO ids,
	 * so turning it back on does not send them twice). A new key starts downloads afresh.
	 */
	function save_location($station_id, $token, $realtime, $download) {
		$this->ensure_schema();
		$token = trim((string) $token);
		$old = $this->db->where('station_id', $station_id)->get('dxqso_station')->row();
		if ($token === '') {
			$this->db->where('station_id', $station_id)->delete('dxqso_station');
			return;
		}
		$row = array('station_token' => $token, 'realtime' => max(-1, min(1, (int) $realtime)),
			'download' => ((int) $download === 1) ? 1 : 0);
		if (!$old) {
			$this->db->insert('dxqso_station', array_merge($row, array('station_id' => $station_id)));
			return;
		}
		if ($old->station_token !== $token) {
			$row['synced_until'] = null;
		}
		$this->db->where('station_id', $station_id)->update('dxqso_station', $row);
	}

	/* ── Schema (own tables, created on first use) ─────────────────────────────────── */

	function ensure_schema() {
		if (self::$schema_ready) {
			return;
		}
		$have = array();
		foreach ($this->db->query("show tables like 'dxqso\\_%'")->result_array() as $r) {
			$have[reset($r)] = true;
		}
		$table = $this->config->item('table_name');

		if (!isset($have['dxqso_station'])) {
			$this->db->query('create table if not exists dxqso_station (' .
				' station_id int unsigned not null primary key,' .
				' station_token varchar(512) not null,' .
				// 1 = send each QSO when it is saved, 0 = scheduled upload only, -1 = disabled
				// (set automatically when DxQSO refuses the key).
				' realtime tinyint not null default 1,' .
				' download tinyint not null default 1,' .
				// The DxQSO time of the last completed download (ISO-8601, UTC). NULL = never.
				' synced_until varchar(40) null default null,' .
				// 1 = a full download has brought the QRZ confirmations (1.1.1). See fetch_qrz_confirmations.
				' qrz_fetched tinyint not null default 0' .
				') engine=InnoDB default charset=utf8mb4');
			// Earlier builds kept these on station_profile: carry them over once.
			if ($this->db->field_exists('dxqso_station_token', 'station_profile')) {
				$this->db->query('insert ignore into dxqso_station (station_id, station_token, realtime, download, synced_until)' .
					' select station_id, dxqso_station_token, dxqso_realtime, dxqso_download, dxqso_synced_until' .
					" from station_profile where coalesce(dxqso_station_token, '') <> ''");
			}
		} elseif (!$this->db->field_exists('qrz_fetched', 'dxqso_station')) {
			$this->db->query('alter table dxqso_station add column qrz_fetched tinyint not null default 0');   // from 1.1.0
		}
		if (!isset($have['dxqso_qso'])) {
			$this->db->query('create table if not exists dxqso_qso (' .
				' qso_key bigint unsigned not null primary key,' .
				' station_id int unsigned not null,' .
				' qso_id varchar(64) null default null,' .
				' status char(1) not null,' .
				' uploaded_at datetime null default null,' .
				' key idx_dxqso_qso_id (qso_id),' .
				' key idx_dxqso_qso_station (station_id)' .
				') engine=InnoDB default charset=utf8mb4');
			// Earlier builds kept these on the QSO table: carry them over once.
			if ($this->db->field_exists('COL_DXQSO_QSO_ID', $table)) {
				$this->db->query('insert ignore into dxqso_qso (qso_key, station_id, qso_id, status, uploaded_at)' .
					' select COL_PRIMARY_KEY, station_id, nullif(COL_DXQSO_QSO_ID, ""),' .
					' if(COL_DXQSO_UPLOAD_STATUS in ("M", "R"), COL_DXQSO_UPLOAD_STATUS, "Y"), COL_DXQSO_UPLOAD_DATE from ' . $table .
					' where COL_DXQSO_UPLOAD_STATUS in ("Y", "M", "R")' .
					' or (COL_DXQSO_QSO_ID is not null and COL_DXQSO_QSO_ID <> "")');
			}
		}
		if (!isset($have['dxqso_pending_deletes'])) {
			$this->db->query('create table if not exists dxqso_pending_deletes (' .
				' id int unsigned not null auto_increment primary key,' .
				' station_id int unsigned not null,' .
				' qso_id varchar(64) not null,' .
				' created_at datetime not null' .
				') engine=InnoDB default charset=utf8mb4');
		}
		self::$schema_ready = true;
	}

	/* ── Plugin hooks ──────────────────────────────────────────────────────────────── */

	/*
	 * qso.action.after_save. Sends a typed-in QSO now when its location sends in real time.
	 * Imports wait for the next upload, and a QSO the download is importing is never sent back.
	 * Returns error messages (Cloudlog does not show plugin messages; they are logged).
	 */
	function qso_saved($qso_key, $data, $source) {
		if (self::$downloading) {
			self::$last_saved_id = (int) $qso_key;
			return array();
		}
		if ($source !== 'manual') {
			return array();
		}
		$station = $this->cached_station($data['station_id'] ?? null);
		if (!$station || (int) $station->dxqso_realtime !== 1) {
			return array();
		}
		$r = $this->upload_one($qso_key);
		return $r['errors'] ?? array();
	}

	/* qso.action.after_edit: a QSO already sent (or rejected) is sent again, with its DxQSO id. */
	function qso_edited($qso_key) {
		$this->ensure_schema();
		$this->db->where('qso_key', $qso_key)->where_in('status', array('Y', 'R'))
			->update('dxqso_qso', array('status' => 'M'));
	}

	/*
	 * qso.action.before_delete (Cloudlog 3.1+). A synced QSO deleted here is queued for DxQSO and,
	 * for a real-time location, sent at once; otherwise it goes with the next upload. A QSO the
	 * download is deleting never reaches here (the download deletes the row directly).
	 * Returns error messages.
	 */
	function qso_deleting($qso_key, $station_id) {
		if (self::$downloading || !$qso_key) {
			return array();
		}
		$this->ensure_schema();
		$map = $this->db->where('qso_key', (int) $qso_key)->get('dxqso_qso')->row();
		if (!$map) {
			return array();
		}
		$this->db->where('qso_key', (int) $qso_key)->delete('dxqso_qso');
		$station = $this->cached_station($station_id ?: $map->station_id);
		if (!$station || $map->qso_id === null || $map->qso_id === '') {
			return array();     // never reached DxQSO, or the location no longer syncs
		}
		$this->db->insert('dxqso_pending_deletes', array('station_id' => $station->station_id,
			'qso_id' => $map->qso_id, 'created_at' => date('Y-m-d H:i:s')));
		$errors = array();
		if ((int) $station->dxqso_realtime === 1) {
			$this->flush_deletes($station, $errors);
		}
		return $errors;
	}

	/*
	 * cron.action.run (Cloudlog 3.1+, the plugin cron job): send and fetch for every location that
	 * syncs, as Sync now does. Returns one line per location plus any errors.
	 */
	function cron_run() {
		$lines = array();
		$this->purge_orphans();
		foreach ($this->stations() as $station) {
			$up = $this->upload_station($station);
			$down = ((int) $station->dxqso_download === 1) ? $this->download_station($station) : null;
			$line = sprintf('%s: sent %d, rejected %d, deleted on DxQSO %d', $station->station_callsign,
				$up['sent'], $up['rejected'], $up['deleted']);
			if ($down) {
				$line .= sprintf(', new %d, updated %d, matched %d, deleted here %d', $down['inserted'],
					$down['updated'], $down['linked'], $down['deleted']);
			}
			$lines[] = $line;
			foreach (array_merge($up['errors'], $down ? $down['errors'] : array()) as $e) {
				$lines[] = $station->station_callsign . ': ' . $e;
			}
		}
		return $lines;
	}

	private function cached_station($station_id) {
		if ($station_id === null || $station_id === '') {
			return null;
		}
		if (!array_key_exists($station_id, $this->station_cache)) {
			$this->station_cache[$station_id] = $this->station($station_id);
		}
		return $this->station_cache[$station_id];
	}

	/* Record what DxQSO said about one QSO. A null id keeps the one already held. */
	private function set_qso_state($qso_key, $station_id, $status, $qso_id = null) {
		$now = date('Y-m-d H:i:s');
		if ($qso_id !== null && $qso_id !== '') {
			$this->db->query('insert into dxqso_qso (qso_key, station_id, qso_id, status, uploaded_at) values (?, ?, ?, ?, ?)' .
				' on duplicate key update station_id = values(station_id), qso_id = values(qso_id), status = values(status), uploaded_at = values(uploaded_at)',
				array($qso_key, $station_id, $qso_id, $status, $now));
		} else {
			$this->db->query('insert into dxqso_qso (qso_key, station_id, status, uploaded_at) values (?, ?, ?, ?)' .
				' on duplicate key update station_id = values(station_id), status = values(status), uploaded_at = values(uploaded_at)',
				array($qso_key, $station_id, $status, $now));
		}
	}

	/* ── HTTP ──────────────────────────────────────────────────────────────────────── */

	/*
	 * One API call. Returns ['code' => int, 'body' => decoded JSON|null, 'next' => X-Next-Token|null,
	 * 'error' => string|null]. Never throws.
	 */
	function request($method, $path, $station_token, $query = array(), $body = null) {
		$url = $this->api_url() . $path . ($query ? '?' . http_build_query($query) : '');
		$headers = array(
			'Authorization: Bearer ' . $this->vendor_token(),
			'dxqso-station-token: Bearer ' . $station_token,
			'Accept: application/json',
		);
		$next = null;
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, 120);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_USERAGENT, 'Cloudlog DxQSO-sync-plugin');
		if ($method === 'POST') {
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
			$headers[] = 'Content-Type: application/json';
		}
		if (isset($query['__next'])) {
			unset($query['__next']);
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$next) {
			if (stripos($line, 'x-next-token:') === 0) {
				$value = trim(substr($line, strlen('x-next-token:')));
				$next = ($value === '') ? null : $value;
			}
			return strlen($line);
		});
		$raw = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error = ($raw === false) ? curl_error($ch) : null;
		curl_close($ch);
		$decoded = ($raw !== false && $raw !== '') ? json_decode($raw, true) : null;
		return array('code' => $code, 'body' => $decoded, 'next' => $next, 'error' => $error,
			'raw' => is_string($raw) ? substr($raw, 0, 500) : '');
	}

	/*
	 * Is the token itself refused, so syncing this station location should stop? Every 401 is,
	 * and a 403 only for a revoked or inactive token. Any other 403 is about the request, not
	 * the token: READ_ONLY_KEY (a read-only account key asked to upload or delete) must not
	 * switch off the download as well. The call is reported and retried instead.
	 */
	const TOKEN_REFUSED_403 = array('STATION_REVOKED', 'STATION_INACTIVE', 'ACCOUNT_KEY_REVOKED',
		'VENDOR_INACTIVE', 'VENDOR_EXPIRED');

	private function auth_failed($response) {
		if ($response['code'] === 401) {
			return true;
		}
		if ($response['code'] === 403) {
			$code = is_array($response['body']) ? ($response['body']['error'] ?? '') : '';
			return in_array($code, self::TOKEN_REFUSED_403, true);
		}
		return false;
	}

	/* ── Upload ────────────────────────────────────────────────────────────────────── */

	/*
	 * Send one station's pending QSOs and deletes. Returns
	 * ['sent' => n, 'rejected' => n, 'deleted' => n, 'errors' => [...]].
	 */
	function upload_station($station) {
		$result = array('sent' => 0, 'rejected' => 0, 'deleted' => 0, 'errors' => array());
		$result['deleted'] = $this->flush_deletes($station, $result['errors']);

		if (!$this->load->is_loaded('AdifHelper')) {
			$this->load->library('AdifHelper');
		}
		$table = $this->config->item('table_name');
		$last_key = 0;
		while (true) {
			$rows = $this->db->query(
				'select q.*, sp.*, d.name as station_country, x.qso_id as dxqso_qso_id from ' . $table . ' q' .
				' left join station_profile sp on q.station_id = sp.station_id' .
				' left outer join dxcc_entities d on q.col_my_dxcc = d.adif' .
				' left join dxqso_qso x on x.qso_key = q.COL_PRIMARY_KEY' .
				' where q.station_id = ? and q.COL_PRIMARY_KEY > ?' .
				' and (x.qso_key is null or x.status in ("N", "M"))' .
				' order by q.COL_PRIMARY_KEY limit ' . self::UPLOAD_BATCH,
				array($station->station_id, $last_key))->result();
			if (!$rows) {
				break;
			}
			$last_key = end($rows)->COL_PRIMARY_KEY;
			if (!$this->upload_rows($station, $rows, $result)) {
				break;     // auth failure or DxQSO unreachable: try again next run
			}
		}
		return $result;
	}

	/* Send one QSO now (real-time upload after it is saved). */
	function upload_one($primary_key) {
		$qso = $this->db->query('select station_id from ' . $this->config->item('table_name') . ' where COL_PRIMARY_KEY = ?', array($primary_key))->row();
		if (!$qso) {
			return null;
		}
		$station = $this->station($qso->station_id);
		if (!$station || (int) $station->dxqso_realtime !== 1) {
			return null;
		}
		if (!$this->load->is_loaded('AdifHelper')) {
			$this->load->library('AdifHelper');
		}
		$rows = $this->db->query(
			'select q.*, sp.*, d.name as station_country, x.qso_id as dxqso_qso_id from ' . $this->config->item('table_name') . ' q' .
			' left join station_profile sp on q.station_id = sp.station_id' .
			' left outer join dxcc_entities d on q.col_my_dxcc = d.adif' .
			' left join dxqso_qso x on x.qso_key = q.COL_PRIMARY_KEY where q.COL_PRIMARY_KEY = ?',
			array($primary_key))->result();
		$result = array('sent' => 0, 'rejected' => 0, 'deleted' => 0, 'errors' => array());
		$this->upload_rows($station, $rows, $result);
		return $result;
	}

	/* Returns false when the run should stop (auth failure, DxQSO unreachable). */
	private function upload_rows($station, $rows, &$result) {
		$payload = array();
		foreach ($rows as $row) {
			$payload[] = $this->qso_payload($row);
		}
		$response = $this->request('POST', '/upload', $station->dxqso_station_token, array(), array('qsos' => $payload));
		if ($this->auth_failed($response)) {
			$this->disable_station($station->station_id, 'DxQSO refused the station token (HTTP ' . $response['code'] . ')');
			$result['errors'][] = sprintf("DxQSO refused the station token for %s. DxQSO sync for this station location has been disabled.", $station->station_callsign);
			return false;
		}
		$results = $response['body']['results'] ?? null;
		if ($response['code'] !== 200 || !is_array($results)) {
			$result['errors'][] = sprintf("DxQSO upload for %s failed: %s", $station->station_callsign,
				$response['error'] ?: ('HTTP ' . $response['code'] . ' ' . ($response['body']['message'] ?? $response['body']['error'] ?? $response['raw'])));
			return false;
		}
		foreach ($rows as $i => $row) {
			$r = $this->match_result($results, $i, $payload[$i]);
			if ($r === null) {
				continue;   // no verdict for this QSO: leave it pending, the next run retries
			}
			if (($r['action'] ?? '') === 'rejected') {
				// 'R' = DxQSO rejected it; an edit here sets it back to M and it is tried again.
				$this->set_qso_state($row->COL_PRIMARY_KEY, $station->station_id, 'R');
				$result['rejected']++;
				$result['errors'][] = sprintf("DxQSO rejected %s on %s %s: %s", $row->COL_CALL,
					$row->COL_TIME_ON, $row->COL_BAND, $r['reason'] ?? '');
				continue;
			}
			$this->set_qso_state($row->COL_PRIMARY_KEY, $station->station_id, 'Y', $r['qso_id'] ?? null);
			$result['sent']++;
		}
		return true;
	}

	/*
	 * The result for the i-th QSO sent. DxQSO returns one result per record in order; the
	 * echoed call/date/time/band confirm the pairing, and a mismatch falls back to a search.
	 */
	private function match_result($results, $i, $sent) {
		$same = function ($r) use ($sent) {
			return strtoupper($r['call'] ?? '') === strtoupper($sent['call'] ?? '')
				&& ($r['qso_date'] ?? '') === ($sent['qso_date'] ?? '')
				&& substr($r['time_on'] ?? '', 0, 4) === substr($sent['time_on'] ?? '', 0, 4);
		};
		if (isset($results[$i]) && $same($results[$i])) {
			return $results[$i];
		}
		foreach ($results as $r) {
			if ($same($r)) {
				return $r;
			}
		}
		return null;
	}

	/* A QSO as DxQSO's JSON upload takes it: every ADIF field Cloudlog exports, lower-case. */
	function qso_payload($row) {
		$fields = $this->parse_adif_record($this->adifhelper->getAdifLine($row));
		$qso = array();
		foreach ($fields as $name => $value) {
			$qso[strtolower($name)] = $value;
		}
		if (!empty($row->dxqso_qso_id)) {
			$qso['qso_id'] = $row->dxqso_qso_id;        // edit that record, do not add another
		}
		return $qso;
	}

	/* {NAME: value} from one ADIF record. Field lengths are honoured, so values may hold '<'. */
	function parse_adif_record($adif) {
		$fields = array();
		$pos = 0;
		while (preg_match('/<([A-Za-z0-9_]+):(\d+)(?::[^>]*)?>/', $adif, $m, PREG_OFFSET_CAPTURE, $pos)) {
			$name = strtoupper($m[1][0]);
			$len = (int) $m[2][0];
			$start = $m[0][1] + strlen($m[0][0]);
			$fields[$name] = substr($adif, $start, $len);
			$pos = $start + $len;
		}
		return $fields;
	}

	/* ── Deletes ───────────────────────────────────────────────────────────────────── */

	/*
	 * Synced QSOs deleted here since (Cloudlog has no delete hook): queue them for DxQSO and
	 * send them now. Only on the operator's say-so, from the DxQSO Sync page, because a whole
	 * location's QSOs deleted in Cloudlog look exactly the same. Returns how many DxQSO deleted.
	 */
	function send_deleted_here($station, &$errors) {
		$this->ensure_schema();
		$gone = $this->deleted_here($station->station_id);
		foreach ($gone as $g) {
			$this->db->insert('dxqso_pending_deletes', array('station_id' => $station->station_id,
				'qso_id' => $g->qso_id, 'created_at' => date('Y-m-d H:i:s')));
		}
		if ($gone) {
			$this->db->where_in('qso_key', array_map(function ($g) { return $g->qso_key; }, $gone))->delete('dxqso_qso');
		}
		return $this->flush_deletes($station, $errors);
	}

	/* Forget QSOs deleted here without deleting them on DxQSO (the next download brings them back). */
	function forget_deleted_here($station_id) {
		$this->ensure_schema();
		$gone = $this->deleted_here($station_id);
		if ($gone) {
			$this->db->where_in('qso_key', array_map(function ($g) { return $g->qso_key; }, $gone))->delete('dxqso_qso');
		}
		return count($gone);
	}

	private function deleted_here($station_id) {
		return $this->db->query('select x.qso_key, x.qso_id from dxqso_qso x left join ' . $this->config->item('table_name') .
			' q on q.COL_PRIMARY_KEY = x.qso_key where x.station_id = ? and q.COL_PRIMARY_KEY is null' .
			' and x.qso_id is not null', array($station_id))->result();
	}

	/* Send this station's queued deletes. Returns how many DxQSO accepted. */
	function flush_deletes($station, &$errors) {
		$done = 0;
		while (true) {
			$pending = $this->db->where('station_id', $station->station_id)->order_by('id')
				->limit(self::DELETE_BATCH)->get('dxqso_pending_deletes')->result();
			if (!$pending) {
				return $done;
			}
			$ids = array_values(array_unique(array_map(function ($p) { return $p->qso_id; }, $pending)));
			$response = $this->request('POST', '/logbook/delete', $station->dxqso_station_token, array(), array('qso_ids' => $ids));
			if ($this->auth_failed($response)) {
				$this->disable_station($station->station_id, 'DxQSO refused the station token on delete (HTTP ' . $response['code'] . ')');
				$errors[] = sprintf("DxQSO refused the station token for %s. DxQSO sync for this station location has been disabled.", $station->station_callsign);
				return $done;
			}
			if ($response['code'] !== 200) {
				$errors[] = sprintf("Deleting QSOs on DxQSO for %s failed (HTTP %s); they will be sent again on the next upload.",
					$station->station_callsign, $response['code'] . ' ' . ($response['body']['message'] ?? $response['body']['error'] ?? ''));
				return $done;
			}
			// Every id DxQSO answered is settled: deleted, not found, or a confirmed QSL it
			// refuses to delete (that QSO comes back on the next download).
			$this->db->where('station_id', $station->station_id)->where_in('qso_id', $ids)->delete('dxqso_pending_deletes');
			foreach (($response['body']['results'] ?? array()) as $r) {
				if (($r['action'] ?? '') === 'deleted') {
					$done++;
				} elseif (($r['action'] ?? '') === 'rejected') {
					$errors[] = sprintf("DxQSO kept QSO %s: %s", $r['qso_id'] ?? '', $r['reason'] ?? '');
				}
			}
		}
	}

	/* ── Download ──────────────────────────────────────────────────────────────────── */

	/*
	 * Apply everything that changed on DxQSO since the last download. Returns
	 * ['inserted' => n, 'updated' => n, 'linked' => n, 'deleted' => n, 'skipped' => n, 'errors' => [...]].
	 * The "synced until" mark only moves when every page was read.
	 */
	function download_station($station) {
		$result = array('inserted' => 0, 'updated' => 0, 'linked' => 0, 'deleted' => 0, 'skipped' => 0, 'errors' => array());
		$started = time();
		$query = array('format' => 'json');
		if (!empty($station->dxqso_synced_until)) {
			$query['qso_since'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($station->dxqso_synced_until) - self::DOWNLOAD_OVERLAP);
		}
		$next = null;
		do {
			$response = $this->request_page($station, $query, $next);
			if ($this->auth_failed($response)) {
				$this->disable_station($station->station_id, 'DxQSO refused the station token on download (HTTP ' . $response['code'] . ')');
				$result['errors'][] = sprintf("DxQSO refused the station token for %s. DxQSO sync for this station location has been disabled.", $station->station_callsign);
				return $result;
			}
			if ($response['code'] !== 200 || !is_array($response['body'])) {
				$result['errors'][] = sprintf("DxQSO download for %s failed: %s", $station->station_callsign,
					$response['error'] ?: ('HTTP ' . $response['code']));
				return $result;
			}
			foreach (($response['body']['qsos'] ?? array()) as $record) {
				$this->apply_record($station, $record, $result);
			}
			$next = $response['next'] ?: ($response['body']['next_token'] ?? null);
		} while (!empty($next));

		$done = array('synced_until' => gmdate('Y-m-d\TH:i:s\Z', $started));
		if (empty($query['qso_since'])) {
			$done['qrz_fetched'] = 1;      // that was everything, QRZ confirmations included
		}
		$this->db->where('station_id', $station->station_id)->update('dxqso_station', $done);
		if (empty($done['qrz_fetched']) && empty($station->dxqso_qrz_fetched)) {
			$this->fetch_qrz_confirmations($station, $result);
		}
		return $result;
	}

	/*
	 * Once per location that synced with 1.1.0, which dropped QRZ confirmations: read the whole log
	 * and fill them in on the QSOs already linked. Nothing else is touched, and "synced until" stays
	 * where it is: a full download leaves out deleted QSOs, so it must not stand in for a normal one.
	 */
	private function fetch_qrz_confirmations($station, &$result) {
		$table = $this->config->item('table_name');
		$next = null;
		do {
			$response = $this->request_page($station, array('format' => 'json'), $next);
			if ($response['code'] !== 200 || !is_array($response['body'])) {
				$result['errors'][] = sprintf("Older QRZ confirmations for %s not fetched, will try again: %s",
					$station->station_callsign, $response['error'] ?: ('HTTP ' . $response['code']));
				return;
			}
			foreach (($response['body']['qsos'] ?? array()) as $record) {
				$record = array_change_key_case($record, CASE_UPPER);
				$qrz = $this->qrz_columns($record);
				if (!$qrz || empty($record['QSO_ID'])) {
					continue;
				}
				$local = $this->db->query('select q.COL_PRIMARY_KEY from dxqso_qso x join ' . $table .
					' q on q.COL_PRIMARY_KEY = x.qso_key where x.qso_id = ? and q.station_id = ? limit 1',
					array($record['QSO_ID'], $station->station_id))->row();
				if ($local) {
					$this->db->where('COL_PRIMARY_KEY', $local->COL_PRIMARY_KEY)->update($table, $qrz);
				}
			}
			$next = $response['next'] ?: ($response['body']['next_token'] ?? null);
		} while (!empty($next));
		$this->db->where('station_id', $station->station_id)->update('dxqso_station', array('qrz_fetched' => 1));
	}

	private function request_page($station, $query, $next) {
		if (empty($next)) {
			return $this->request('GET', '/logbook/download', $station->dxqso_station_token, $query);
		}
		// The page cursor travels as a request header.
		$saved = $this->vendor_token();
		$url = $this->api_url() . '/logbook/download?' . http_build_query($query);
		$ch = curl_init($url);
		$found = null;
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . $saved,
				'dxqso-station-token: Bearer ' . $station->dxqso_station_token,
				'Accept: application/json', 'X-Next-Token: ' . $next),
			CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$found) {
				if (stripos($line, 'x-next-token:') === 0) {
					$v = trim(substr($line, strlen('x-next-token:')));
					$found = ($v === '') ? null : $v;
				}
				return strlen($line);
			},
		));
		$raw = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error = ($raw === false) ? curl_error($ch) : null;
		curl_close($ch);
		return array('code' => $code, 'body' => $raw ? json_decode($raw, true) : null, 'next' => $found,
			'error' => $error, 'raw' => is_string($raw) ? substr($raw, 0, 500) : '');
	}

	/* One downloaded record: delete, update, link or insert. */
	function apply_record($station, $record, &$result) {
		$record = array_change_key_case($record, CASE_UPPER);
		$qso_id = $record['QSO_ID'] ?? '';
		if ($qso_id === '') {
			$result['skipped']++;
			return;
		}
		$table = $this->config->item('table_name');
		$local = $this->db->query('select q.COL_PRIMARY_KEY, q.COL_LOTW_QSL_RCVD, x.status from dxqso_qso x join ' . $table .
			' q on q.COL_PRIMARY_KEY = x.qso_key where x.qso_id = ? and q.station_id = ? limit 1',
			array($qso_id, $station->station_id))->row();

		if (!empty($record['DELETED'])) {
			if ($local) {
				// Cloudlog's Logbook_model::delete() needs a signed-in user and fires no hook, so the
				// row goes directly. Nothing is sent back: it is DxQSO's own deletion.
				$this->db->where('COL_PRIMARY_KEY', $local->COL_PRIMARY_KEY)->delete($table);
				$this->db->where('qso_key', $local->COL_PRIMARY_KEY)->delete('dxqso_qso');
				$result['deleted']++;
			}
			return;
		}

		if ($local) {
			if ($local->status === 'M') {
				$result['skipped']++;    // edited here and not yet sent: this side's edit wins
				return;
			}
			$columns = $this->record_columns($record);
			// DxQSO answers N for every new QSO, before it has ever asked LoTW. That must not undo
			// a confirmation this log already has.
			if ($local->COL_LOTW_QSL_RCVD === 'Y' && ($columns['COL_LOTW_QSL_RCVD'] ?? '') !== 'Y') {
				unset($columns['COL_LOTW_QSL_RCVD'], $columns['COL_LOTW_QSLRDATE']);
			}
			$this->db->where('COL_PRIMARY_KEY', $local->COL_PRIMARY_KEY)->update($table, $columns);
			$this->set_qso_state($local->COL_PRIMARY_KEY, $station->station_id, 'Y');
			$result['updated']++;
			return;
		}

		// Not known by id: the same QSO may already be here, logged before this sync existed.
		$this->load->model('logbook_model');
		$time_on = $this->adif_datetime($record['QSO_DATE'] ?? '', $record['TIME_ON'] ?? '');
		$match = $this->logbook_model->import_check($time_on, $record['CALL'] ?? '', $record['BAND'] ?? '',
			$record['MODE'] ?? '', $station->station_callsign, $station->station_id);
		if (($match[0] ?? '') === 'Found') {
			$existing = $this->db->where('qso_key', $match[1])->get('dxqso_qso')->row();
			if (!$existing || empty($existing->qso_id)) {
				$qrz = $this->qrz_columns($record);
				if ($qrz) {
					$this->db->where('COL_PRIMARY_KEY', $match[1])->update($table, $qrz);
				}
				$this->set_qso_state($match[1], $station->station_id, 'Y', $qso_id);
				$result['linked']++;
				return;
			}
			// The match already carries a DxQSO id, so it is a DIFFERENT DxQSO record: the same
			// station worked again (or logged twice) within the 15-minute window. Import this one
			// too. Skipping it left it out of the log for good (250 of one operator's QSOs).
		}

		$adif = array();
		foreach ($record as $name => $value) {
			// QRZCOM_QSO_DOWNLOAD_*: see record_columns(); the confirmation is written after the import.
			if (in_array($name, array('QSO_ID', 'DELETED', 'DELETED_AT', 'QRZCOM_QSO_DOWNLOAD_STATUS',
					'QRZCOM_QSO_DOWNLOAD_DATE'), true) || is_array($value)) {
				continue;
			}
			$value = (string) $value;
			// ADIF dates are YYYYMMDD; DxQSO sends some (LOTW_QSLRDATE) as "YYYY-MM-DD hh:mm:ss",
			// which a strict import refuses along with the whole QSO.
			if (substr($name, -4) === 'DATE' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m)) {
				$value = $m[1] . $m[2] . $m[3];
			}
			$adif[strtolower($name)] = $value;
		}
		if (empty($adif['station_callsign'])) {
			$adif['station_callsign'] = $station->station_callsign;
		}
		// Cloudlog's parameters, in order: skipDuplicate, markClublog, markLotw, dxccAdif, markQrz,
		// markHrd, skipexport (true: never echo a download back out), operatorName,
		// apicall (true: no signed-in user needed), skipStationCheck, skipCacheClear.
		// The new QSO's id comes from the save hook (qso_saved), never from insert_id() or a
		// call/time/band match, so it can only be this QSO's.
		self::$downloading = true;
		self::$last_saved_id = 0;
		try {
			$error = $this->logbook_model->import($adif, $station->station_id, true, false, false, false, false,
				false, true, false, true, false, false);
		} catch (Throwable $e) {
			$error = $e->getMessage();
		} finally {
			self::$downloading = false;
		}
		if (is_array($error)) {
			$error = $error['error'] ?? '';
		}
		if ($error !== '' && $error !== null) {
			$result['errors'][] = strip_tags((string) $error);
			return;
		}
		$id = (int) self::$last_saved_id;
		if (!$id) {
			$result['errors'][] = sprintf('%s %s %s %s not added', $record['CALL'] ?? '?', $time_on,
				$record['BAND'] ?? '', $record['MODE'] ?? '');
			return;
		}
		if ($id) {
			// The import fills MY_* (grid, park, city, zones...) from this station location. A
			// download is DxQSO's record, made wherever the operator was: keep its own values.
			// (Matters most with an account key, where one location receives every Station.)
			// Cloudlog's import has no field for a QRZ confirmation, so that is written here too.
			$mine = $this->my_columns($record) + $this->qrz_columns($record);
			if ($mine) {
				$this->db->where('COL_PRIMARY_KEY', $id)->update($table, $mine);
			}
			$this->set_qso_state($id, $station->station_id, 'Y', $qso_id);
			$result['inserted']++;
		}
	}

	/* The record's own MY_* columns (only those it carries and the log has). */
	private function my_columns($record) {
		$out = array();
		foreach ($this->record_columns($record) as $col => $value) {
			if (strpos($col, 'COL_MY_') === 0) {
				$out[$col] = $value;
			}
		}
		return $out;
	}

	/* The QSO table's columns: name => true when numeric (INT, DOUBLE...), false otherwise. */
	private function log_columns() {
		if ($this->columns === null) {
			$this->columns = array();
			foreach ($this->db->field_data($this->config->item('table_name')) as $field) {
				$this->columns[$field->name] = (bool) preg_match('/int|double|float|decimal|real/i', (string) $field->type);
			}
		}
		return $this->columns;
	}

	/*
	 * DxQSO's QRZ confirmation, in the columns Cloudlog's own QRZ download fills. ADIF has no
	 * standard field for it, so DxQSO sends APP_DXQSO_QRZ_*. Only a confirmation is written: with
	 * none to report DxQSO sends nothing, and one Cloudlog fetched from QRZ itself must stand.
	 */
	private function qrz_columns($record) {
		if (strtoupper((string) ($record['APP_DXQSO_QRZ_QSL_RCVD'] ?? '')) !== 'Y') {
			return array();
		}
		$out = array('COL_QRZCOM_QSO_DOWNLOAD_STATUS' => 'Y');
		$date = preg_replace('/\D/', '', (string) ($record['APP_DXQSO_QRZ_QSLRDATE'] ?? ''));
		if (strlen($date) >= 8) {
			$out['COL_QRZCOM_QSO_DOWNLOAD_DATE'] = substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2);
		}
		return array_intersect_key($out, $this->log_columns());
	}

	/* COL_* values for an update from a downloaded record: only columns the log has. */
	private function record_columns($record) {
		$this->log_columns();
		// QRZCOM_QSO_DOWNLOAD_* is only ever written by qrz_columns(), from DxQSO's own QRZ
		// confirmation. In ADIF that field means "downloaded from QRZ", not "confirmed", and
		// other loggers' exports carry it that way; copied in, Cloudlog showed it as confirmed.
		$never = array('COL_PRIMARY_KEY' => 1, 'COL_DXQSO_QSO_ID' => 1, 'COL_DXQSO_UPLOAD_STATUS' => 1,
			'COL_DXQSO_UPLOAD_DATE' => 1, 'COL_TIME_ON' => 1, 'COL_TIME_OFF' => 1,
			'COL_QRZCOM_QSO_DOWNLOAD_STATUS' => 1, 'COL_QRZCOM_QSO_DOWNLOAD_DATE' => 1);
		$out = array();
		foreach ($record as $name => $value) {
			$col = 'COL_' . $name;
			if (isset($this->columns[$col]) && !isset($never[$col]) && !is_array($value)) {
				if ($value === '' || $value === null) {
					$out[$col] = null;
				} elseif ($this->columns[$col]) {
					// Cloudlog keeps some ADIF Booleans (QSO_RANDOM, SWL...) in number columns, and
					// MySQL refuses 'Y'/'N' there, which would fail the whole download.
					$v = strtoupper(trim((string) $value));
					if ($v === 'Y') {
						$out[$col] = 1;
					} elseif ($v === 'N') {
						$out[$col] = 0;
					} elseif (is_numeric($v)) {
						$out[$col] = $value;
					}
					// Anything else is not a number: leave the column as it is.
				} else {
					$out[$col] = $value;
				}
			}
		}
		if (!empty($record['QSO_DATE']) && !empty($record['TIME_ON'])) {
			$out['COL_TIME_ON'] = $this->adif_datetime($record['QSO_DATE'], $record['TIME_ON']);
		}
		if (!empty($record['TIME_OFF'])) {
			$out['COL_TIME_OFF'] = $this->adif_datetime($record['QSO_DATE_OFF'] ?? ($record['QSO_DATE'] ?? ''), $record['TIME_OFF']);
		}
		return array_merge($out, $this->qrz_columns($record));
	}

	/* '20261010' + '1405[30]' -> '2026-10-10 14:05:30' */
	function adif_datetime($date, $time) {
		$time = str_pad(preg_replace('/\D/', '', (string) $time), 6, '0');
		$date = preg_replace('/\D/', '', (string) $date);
		if (strlen($date) !== 8) {
			return '';
		}
		return substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2) . ' ' .
			substr($time, 0, 2) . ':' . substr($time, 2, 2) . ':' . substr($time, 4, 2);
	}
}
