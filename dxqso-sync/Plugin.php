<?php

/*
 * DxQSO Sync plugin for Cloudlog: two-way sync with DxQSO. The sync itself is in
 * Dxqso_sync_model.php; this file is what Cloudlog calls.
 *
 *   qso.action.after_save     -> a QSO typed in is sent to DxQSO at once (real-time locations)
 *   qso.action.after_edit     -> an edited QSO is marked to be sent again
 *   qso.action.before_delete  -> a synced QSO deleted here is deleted on DxQSO too (Cloudlog 3.1+)
 *   cron.action.run           -> scheduled upload and download (Cloudlog 3.1+)
 *   Awards menu page          -> settings per station location, Sync now, deletes made here
 *
 * Cloudlog disables a plugin whose hook throws, so every hook catches its own errors: a
 * network or database problem must never switch the sync off.
 */
class DxqsoSyncPlugin {

	private $CI;
	private $sync = null;

	public function __construct($CI) {
		$this->CI = $CI;
	}

	private function sync() {
		if ($this->sync === null) {
			require_once __DIR__ . '/Dxqso_sync_model.php';
			$this->sync = new Dxqso_sync_model();
		}
		return $this->sync;
	}

	/* ── Hooks ─────────────────────────────────────────────────────────────────────── */

	public function onAfterSave($payload, $context) {
		try {
			$errors = $this->sync()->qso_saved($payload['qso_id'] ?? 0, $payload['qso'] ?? array(), $context['source'] ?? '');
			foreach ($errors as $e) {
				log_message('error', 'DxQSO sync: ' . $e);
			}
		} catch (Throwable $e) {
			log_message('error', 'DxQSO sync, after save: ' . $e->getMessage());
		}
	}

	public function onAfterEdit($payload, $context) {
		try {
			$this->sync()->qso_edited((int) ($payload['qso_id'] ?? 0));
		} catch (Throwable $e) {
			log_message('error', 'DxQSO sync, after edit: ' . $e->getMessage());
		}
	}

	public function onBeforeDelete($payload, $context) {
		try {
			$errors = $this->sync()->qso_deleting((int) ($payload['qso_id'] ?? 0), $context['station_id'] ?? null);
			foreach ($errors as $e) {
				log_message('error', 'DxQSO sync: ' . $e);
			}
		} catch (Throwable $e) {
			log_message('error', 'DxQSO sync, before delete: ' . $e->getMessage());
		}
	}

	public function onCron($payload, $context) {
		try {
			foreach ($this->sync()->cron_run() as $line) {
				log_message('info', 'DxQSO sync: ' . $line);
			}
		} catch (Throwable $e) {
			log_message('error', 'DxQSO sync, scheduled run: ' . $e->getMessage());
		}
	}

	/* ── Page (Awards menu) ────────────────────────────────────────────────────────── */

	public function renderPage($ctx) {
		$user_id = (int) ($ctx['user_id'] ?? 0);
		$sync = $this->sync();
		$notice = '';
		$report = array();

		$action = (string) $this->CI->input->post('dxqso_action');
		if ($action !== '' && $user_id) {
			$station_id = (int) $this->CI->input->post('station_id');
			if ($action === 'save') {
				$posted = $this->CI->input->post('location');
				$saved = 0;
				foreach ((is_array($posted) ? $posted : array()) as $id => $values) {
					if ($this->owns($user_id, $id)) {
						$sync->save_location((int) $id, $values['token'] ?? '', $values['realtime'] ?? 1, $values['download'] ?? 1);
						$saved++;
					}
				}
				$notice = sprintf('Settings saved for %d station location%s.', $saved, $saved === 1 ? '' : 's');
			} elseif ($action === 'sync') {
				$sync->purge_orphans();
				foreach ($sync->stations() as $station) {
					if ((int) $station->user_id !== $user_id) {
						continue;
					}
					$up = $sync->upload_station($station);
					$down = ((int) $station->dxqso_download === 1) ? $sync->download_station($station) : null;
					$line = sprintf('%s (%s): sent %d, rejected %d, deleted on DxQSO %d', $station->station_profile_name,
						$station->station_callsign, $up['sent'], $up['rejected'], $up['deleted']);
					if ($down) {
						$line .= sprintf(' · new %d, updated %d, matched %d, deleted here %d', $down['inserted'],
							$down['updated'], $down['linked'], $down['deleted']);
					}
					$report[] = $line;
					foreach (array_merge($up['errors'], $down ? $down['errors'] : array()) as $e) {
						$report[] = '    ' . $e;
					}
				}
				if (!$report) {
					$report[] = 'No station location has a DxQSO key yet.';
				}
			} elseif ($action === 'send_deletes' && $this->owns($user_id, $station_id)) {
				$station = $sync->station($station_id);
				$errors = array();
				$done = $station ? $sync->send_deleted_here($station, $errors) : 0;
				$notice = sprintf('Deleted %d QSO%s on DxQSO.', $done, $done === 1 ? '' : 's') . ($errors ? ' ' . implode(' ', $errors) : '');
			} elseif ($action === 'forget_deletes' && $this->owns($user_id, $station_id)) {
				$n = $sync->forget_deleted_here($station_id);
				$notice = sprintf('Kept %d QSO%s on DxQSO; the next download brings them back here.', $n, $n === 1 ? '' : 's');
			}
		}

		return array('page_title' => 'DxQSO Sync', 'content' => $this->page($sync->user_locations($user_id), $notice, $report));
	}

	private function owns($user_id, $station_id) {
		return ctype_digit((string) $station_id) && $this->CI->db->where('station_id', (int) $station_id)
			->where('user_id', $user_id)->count_all_results('station_profile') === 1;
	}

	private function page($locations, $notice, $report) {
		$h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
		$url = $h(site_url('plugin_awards/view/dxqso-sync'));
		$sync = $this->sync();
		ob_start();
		?>
<div class="container">
	<?php if ($notice !== '') { ?><div class="alert alert-info"><?= $h($notice); ?></div><?php } ?>

	<div class="card mb-3"><div class="card-body">
		<p>Keeps a station location in step with DxQSO, both ways: QSOs logged here are sent to DxQSO, and QSOs added, changed or deleted on DxQSO (from LoTW, QRZ, other loggers or apps) come back here.</p>
		<p class="mb-0 text-muted small">Paste a key from your <a href="https://dxqso.net/lotw/stations/" target="_blank" rel="noopener">DxQSO Stations page</a>: a Station's API token keeps this location in step with that one Station; an account API key covers every Station on the account. Leave the key empty to stop syncing a location.</p>
	</div></div>

	<div class="alert alert-secondary small">
		On Cloudlog 3.1 and later, the sync also runs on a schedule (Cloudlog's <i>plugins cron</i> job, hourly unless an admin changes it), and a synced QSO you delete here is deleted on DxQSO too. <b>Sync now</b> runs it at any time.
	</div>

	<?php if (!$locations) { ?>
		<p>You have no station locations yet.</p>
	<?php } else { ?>
	<form method="post" action="<?= $url; ?>" autocomplete="off">
		<input type="hidden" name="dxqso_action" value="save">
		<div class="table-responsive"><table class="table table-striped align-middle">
			<thead><tr><th>Station location</th><th style="min-width: 18em;">DxQSO key</th><th>Send QSOs to DxQSO</th><th>Bring DxQSO changes here</th><th>Status</th></tr></thead>
			<tbody>
			<?php foreach ($locations as $loc) {
				$n = 'location[' . (int) $loc->station_id . ']';
				$on = ($loc->station_token !== ''); ?>
				<tr>
					<td><?= $h($loc->station_profile_name); ?><br><span class="small"><?= $h($loc->station_callsign); ?></span></td>
					<td>
						<input type="password" class="form-control form-control-sm dxqso-key" name="<?= $n; ?>[token]" value="<?= $h($loc->station_token); ?>" aria-label="DxQSO key">
						<?php if ($on) { ?><div class="form-text small"><?= $h($sync->describe_key($loc->station_token)); ?></div><?php } ?>
					</td>
					<td><select class="form-select form-select-sm" name="<?= $n; ?>[realtime]">
						<option value="1" <?= ((int) $loc->realtime === 1) ? 'selected' : ''; ?>>As each QSO is saved</option>
						<option value="0" <?= ((int) $loc->realtime === 0) ? 'selected' : ''; ?>>On the schedule or Sync now</option>
						<option value="-1" <?= ((int) $loc->realtime === -1) ? 'selected' : ''; ?>>Paused</option>
					</select></td>
					<td><select class="form-select form-select-sm" name="<?= $n; ?>[download]">
						<option value="1" <?= ((int) $loc->download === 1) ? 'selected' : ''; ?>>Yes</option>
						<option value="0" <?= ((int) $loc->download === 0) ? 'selected' : ''; ?>>No</option>
					</select></td>
					<td class="small">
						<?php if (!$on) { ?><span class="text-muted">Not synced</span><?php } else { ?>
							<?php if ((int) $loc->realtime === -1) { ?><span class="badge bg-warning text-dark">Paused</span><br><?php } ?>
							<?= (int) $loc->synced; ?> synced, <?= (int) $loc->waiting; ?> waiting<?php if ($loc->rejected) { ?>, <span class="text-danger"><?= (int) $loc->rejected; ?> rejected</span><?php } ?><br>
							<span class="text-muted">Last download: <?= $loc->synced_until ? $h(str_replace(array('T', 'Z'), array(' ', ' UTC'), $loc->synced_until)) : 'never'; ?></span>
						<?php } ?>
					</td>
				</tr>
			<?php } ?>
			</tbody>
		</table></div>
		<p class="text-muted small">A location is paused automatically when DxQSO refuses its key. Choose a send option again to resume it.</p>
		<button type="submit" class="btn btn-primary">Save</button>
		<label class="ms-2 small"><input type="checkbox" id="dxqso-show-keys"> Show keys</label>
	</form>
	<form method="post" action="<?= $url; ?>" class="mt-2">
		<input type="hidden" name="dxqso_action" value="sync">
		<button type="submit" class="btn btn-secondary">Sync now</button>
	</form>
	<?php if ($report) { ?><pre class="mt-3 small" style="white-space: pre-wrap;"><?= $h(implode("\n", $report)); ?></pre><?php } ?>

	<?php foreach ($locations as $loc) { if ((int) $loc->deleted_here > 0) { ?>
	<div class="card mt-3 border-warning"><div class="card-body">
		<p class="mb-2"><b><?= $h($loc->station_profile_name); ?>:</b> <?= (int) $loc->deleted_here; ?> QSO<?= (int) $loc->deleted_here === 1 ? '' : 's'; ?> synced with DxQSO <?= (int) $loc->deleted_here === 1 ? 'was' : 'were'; ?> deleted here. Delete <?= (int) $loc->deleted_here === 1 ? 'it' : 'them'; ?> on DxQSO too?</p>
		<form method="post" action="<?= $url; ?>" class="d-inline">
			<input type="hidden" name="dxqso_action" value="send_deletes"><input type="hidden" name="station_id" value="<?= (int) $loc->station_id; ?>">
			<button type="submit" class="btn btn-sm btn-danger">Delete on DxQSO</button>
		</form>
		<form method="post" action="<?= $url; ?>" class="d-inline ms-2">
			<input type="hidden" name="dxqso_action" value="forget_deletes"><input type="hidden" name="station_id" value="<?= (int) $loc->station_id; ?>">
			<button type="submit" class="btn btn-sm btn-outline-secondary">Keep on DxQSO</button>
		</form>
	</div></div>
	<?php } } ?>
	<?php } ?>
</div>
<script>
document.getElementById('dxqso-show-keys')?.addEventListener('change', function () {
	document.querySelectorAll('.dxqso-key').forEach(function (i) { i.type = this.checked ? 'text' : 'password'; }, this);
});
</script>
		<?php
		return ob_get_clean();
	}
}
