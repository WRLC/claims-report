<?php
declare(strict_types=1);
require __DIR__.'/src/bootstrap.php';
require_admin();

$directoryRows = university_catalog_rows();
$available = $directoryRows !== null;
$institutions = db()->query('SELECT name FROM institutions WHERE active=1 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
$contactNames = db()->query('SELECT DISTINCT university FROM resource_sharing_contacts ORDER BY university')->fetchAll(PDO::FETCH_COLUMN);
$entries = array_filter(university_catalog_entries($institutions,$contactNames,$directoryRows ?? []), static fn(array $entry): bool => !university_catalog_service($entry['value']));
$error = '';
$edit = resource_sharing_university_key(is_string($_GET['edit'] ?? null) ? $_GET['edit'] : '');
$nameInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $key = resource_sharing_university_key(is_string($_POST['university_key'] ?? null) ? $_POST['university_key'] : '');
    $nameInput = trim(is_string($_POST['display_name'] ?? null) ? $_POST['display_name'] : '');
    $target = $action === 'add' ? null : ($entries[$key] ?? null);
    if ($action === 'rename') $edit = $key;
    if (!$available) {
        $error = 'The university catalog needs its database migration before changes can be saved.';
    } elseif (!in_array($action,['add','rename','remove','restore'],true)) {
        $error = 'Choose a valid university action.';
    } elseif ($action !== 'add' && !$target) {
        $error = 'That university was not found. Refresh the list and try again.';
    } elseif ($action === 'remove' && $target['protected']) {
        $error = 'An active staff institution cannot be removed from the catalog.';
    } elseif (($action === 'add' || $action === 'rename') && ($problem = university_catalog_label_error($nameInput,$entries,$action === 'rename' ? $key : null))) {
        $error = $problem;
    } else {
        $value = $target['value'] ?? $nameInput;
        $label = in_array($action,['add','rename'],true) ? $nameInput : $target['label'];
        $active = $action === 'remove' ? false : ($action === 'restore'||$action === 'add'||$target['active']);
        try {
            if ($target['stored'] ?? false) {
                $q = db()->prepare('UPDATE university_catalog SET display_name=?,active=? WHERE university_key=?');
                $q->execute([$label,(int)$active,$value]);
            } else {
                $q = db()->prepare('INSERT INTO university_catalog(university_key,display_name,active) VALUES(?,?,?)');
                $q->execute([$value,$label,(int)$active]);
            }
            flash(match ($action) {'remove'=>'University removed from new selections. Existing records were kept.','restore'=>'University restored.','add'=>'University added.',default=>'University name saved.'});
            redirect('universities.php');
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '23000') throw $e;
            $error = 'That name is already in the catalog. Refresh the list and try again.';
        }
    }
}

render_start('Admin · Universities');
?>
<div class="page-title">
  <div><p class="eyebrow">Administration</p><h1>Universities</h1>
    <p class="muted">Manage names in the Resource Sharing Contact List and Partner Library dropdowns. Active staff institutions also use these display names in their institution dropdowns.</p>
  </div>
</div>
<nav class="admin-sections" aria-label="Administration">
  <a href="admin.php">User accounts</a>
  <a href="admin.php?section=resource-sharing">Resource Sharing Contact List</a>
  <a href="universities.php" aria-current="page">Universities</a>
  <a href="dashboard.php">Usage dashboard</a>
</nav>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?=h($error)?></div><?php endif ?>
<?php if (!$available): ?>
  <section class="card"><h2>Setup required</h2><p>Run <code>php bin/migrate-university-catalog.php</code> on the server to enable editing. Existing dropdowns continue to work.</p></section>
<?php else: ?>
<section class="card">
  <?php if (isset($entries[$edit])): ?>
    <h2>Edit university name</h2>
    <p class="muted">This changes the display name only. The university’s contact details, cases and staff access stay linked.</p>
    <form method="post" action="universities.php" class="form-grid">
      <input type="hidden" name="_csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="action" value="rename">
      <input type="hidden" name="university_key" value="<?=h($entries[$edit]['value'])?>">
      <label>University name<input name="display_name" value="<?=h($error !== '' ? $nameInput : $entries[$edit]['label'])?>" maxlength="160" required></label>
      <div class="actions"><button>Save name</button><a class="button secondary" href="universities.php">Cancel</a></div>
    </form>
  <?php else: ?>
    <h2>Add a university</h2>
    <p class="muted">Adding a name does not create a staff institution or an Alma connection.</p>
    <form method="post" action="universities.php" class="form-grid">
      <input type="hidden" name="_csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="action" value="add">
      <label>University name<input name="display_name" value="<?=h($error !== '' && ($_POST['action'] ?? '') === 'add' ? $nameInput : '')?>" maxlength="160" required></label>
      <div class="actions"><button>Add university</button></div>
    </form>
  <?php endif ?>
</section>
<?php endif ?>
<section class="card">
  <h2>University list</h2>
  <p class="muted">Removing a name hides it from new selections without deleting contacts or cases. Active staff institutions can be renamed, but not removed here.</p>
  <div class="table-wrap"><table><thead><tr><th>University name</th><th>Status</th><?php if ($available): ?><th>Actions</th><?php endif ?></tr></thead><tbody>
  <?php foreach ($entries as $entry): ?>
    <tr>
      <td><?=h($entry['label'])?></td>
      <td><?=!$entry['active'] ? 'Removed' : ($entry['protected'] ? 'Active staff institution' : 'Available')?></td>
      <?php if ($available): ?>
      <td><div class="account-actions">
        <a class="button secondary" href="universities.php?<?=h(http_build_query(['edit'=>$entry['value']]))?>" aria-label="<?=h('Edit '.$entry['label'])?>">Edit</a>
        <?php if (!$entry['protected']): ?>
        <form method="post" action="universities.php">
          <input type="hidden" name="_csrf" value="<?=h(csrf_token())?>">
          <input type="hidden" name="university_key" value="<?=h($entry['value'])?>">
          <button type="submit" class="secondary<?=$entry['active']?' danger':''?>" name="action" value="<?=$entry['active']?'remove':'restore'?>" aria-label="<?=h(($entry['active']?'Remove ':'Restore ').$entry['label'])?>"><?=$entry['active']?'Remove':'Restore'?></button>
        </form>
        <?php endif ?>
      </div></td>
      <?php endif ?>
    </tr>
  <?php endforeach ?>
  </tbody></table></div>
</section>
<?php render_end();
