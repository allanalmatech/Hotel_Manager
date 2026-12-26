<?php
declare(strict_types=1);

use Hms\Mailer;
use Hms\Reports;

$zone = $property['timezone'];
$typed = static fn(string $key, string $default = ''): string => $GLOBALS['errorMessage'] !== '' && is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;
$names = array_column($data['categories'], 'name', 'id');
$span = static function (array $row): string {
    [$from, $to] = [new DateTimeImmutable($row['period_from']), new DateTimeImmutable($row['period_to'])];
    return $from == $to ? $to->format('j F Y') : $from->format('j M') . ' to ' . $to->format('j M Y');
};
$checked = $property['mail_checked_at'];
$late = $checked === null || strtotime($checked . ' UTC') < time() - 3600;
$days = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
$button = static function (string $action, string $field, $id, string $label, string $class = 'quiet'): void { ?><form method="post"><?php formToken($action); ?><input type="hidden" name="<?= $field ?>" value="<?= e($id) ?>"><button class="<?= $class ?>"><?= e($label) ?></button></form><?php };
?>
<p>The system sends these by itself. Each one covers a finished day, week, month or year.</p>
<?php if (!$data['ready']): ?><p class="notice wait"><?= icon('warning') ?><span><b>Email is not set up on the server yet.</b> The person who looks after the server adds the mail settings listed in the deployment guide.</span></p>
<?php elseif ($late && $data['schedules']): ?><p class="notice wait"><?= icon('warning') ?><span><b><?= $checked === null ? 'The sender has not run yet.' : 'The sender last ran ' . e(hotelTime($checked, $zone)) . '.' ?></b> Reports go out only while it runs. The deployment guide shows how to start it.</span></p><?php endif; ?>
<div class="mail-page"><div>
<section class="card"><h2>Being sent now</h2>
  <?php if (!$data['schedules']): ?><p>None yet. Add the first one.</p><?php endif; ?>
  <?php foreach ($data['schedules'] as $row): $chosen = array_intersect_key($names, array_flip(json_decode($row['categories'], true))); [$from, $to] = Mailer::period($row['frequency'], new DateTimeImmutable($data['today'])); ?>
  <details class="row"><summary><?= e(Reports::ALL[$row['report']][0]) ?> <?= $row['active'] ? badge('good', 'On') : badge($row['problem'] === '' ? 'wait' : 'bad', $row['problem'] === '' ? 'Paused' : 'Stopped') ?>
      <small><?= e(Mailer::when($row)) ?><?= $chosen ? '. ' . e(implode(', ', $chosen)) : '' ?>. To <?= count($row['people']) ?> <?= count($row['people']) === 1 ? 'person' : 'people' ?></small><?php if ($row['problem'] !== ''): ?><small><?= e($row['problem']) ?></small><?php endif; ?></summary>
    <?php foreach ($row['people'] as $person): ?><div class="ask"><div><b><?= e($person['email']) ?></b><small><?= $person['confirmed_at'] ? 'Confirmed' : ($person['stopped_at'] ? 'Stopped the emails' : ($person['asked_at'] ? 'Has not confirmed yet' : 'Has not been asked yet')) ?></small></div><?php if (!$person['confirmed_at'] && $data['ready']) { $button('ask-again', 'recipient_id', $person['id'], 'Ask again'); } ?></div><?php endforeach; ?>
    <p><small>Set up by <?= e($row['staff']) ?>.<?= $row['active'] ? ' Next: ' . e(hotelTime($row['next_run'], $zone, 'j M Y, H:i')) . '.' : '' ?></small></p>
    <div class="tabs"><a class="button quiet" href="?<?= e(http_build_query(['page' => 'reports', 'report' => $row['report'], 'from' => $from, 'to' => $to, 'categories' => json_decode($row['categories'], true)])) ?>"><?= icon('eye') ?>See the last one</a>
      <?php if ($data['ready'] && $row['active']) { $button('send-schedule', 'schedule_id', $row['id'], 'Send the last one now'); } $button('switch-schedule', 'schedule_id', $row['id'], $row['active'] ? 'Pause' : 'Start again'); $button('remove-schedule', 'schedule_id', $row['id'], 'Remove', 'bad'); ?></div>
  </details><?php endforeach; ?></section>
<section class="card"><h2>Last sent</h2><?php if (!$data['sends']): ?><p>Nothing yet.</p><?php endif; ?>
  <?php foreach ($data['sends'] as $row): ?><div class="ask"><div><b><?= e(Reports::ALL[$row['report']][0]) ?>, <?= e($span($row)) ?></b><small><?= e($row['email']) ?>, <?= e(hotelTime($row['sent_at'] ?? $row['created_at'], $zone)) ?></small><?php if ($row['problem'] !== ''): ?><small><?= e($row['problem']) ?><?= $row['status'] === 'waiting' ? ' Next try ' . e(hotelTime($row['next_try'], $zone, 'H:i')) . '.' : '' ?></small><?php endif; ?></div>
    <div class="tabs"><?= $row['status'] === 'sent' ? badge('good', 'Sent') : ($row['status'] === 'waiting' ? badge('wait', 'Waiting') : badge('bad', 'Not sent')) ?><?php if ($row['status'] === 'failed' && $data['ready']) { $button('retry-send', 'send_id', $row['id'], 'Try again'); } ?></div></div><?php endforeach; ?></section>
</div>
<?php if ($data['ready']): ?><form method="post" class="card mail-form"><?php formToken('add-schedule'); ?><h2>Add a report to send</h2>
  <label>Which report<select name="report"><?php foreach ($data['reports'] as $key => [$label]): ?><option value="<?= e($key) ?>"<?= $typed('report') === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
  <?php if ($data['categories']): ?><fieldset class="for-services"><legend>Which services <span>(choose none for all of them)</span></legend><div class="picks"><?php foreach ($data['categories'] as $category): ?><label><input type="checkbox" name="categories[]" value="<?= e($category['id']) ?>"><?= icon($category['icon']) ?><?= e($category['name']) ?></label><?php endforeach; ?></div></fieldset><?php endif; ?>
  <fieldset><legend>How often</legend><div class="options"><?php foreach (Mailer::OFTEN as $key => $label): ?><label><input type="radio" name="frequency" value="<?= $key ?>"<?= $typed('frequency', 'day') === $key ? ' checked' : '' ?>><span><?= $label ?></span></label><?php endforeach; ?></div></fieldset>
  <div class="pair"><label class="for-week">Day<select name="weekday"><?php foreach ($days as $number => $label): ?><option value="<?= $number ?>"<?= $typed('weekday') === (string)$number ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
    <label class="for-month">Day of the month<select name="monthday"><?php for ($number = 1; $number <= 28; $number++): ?><option<?= $typed('monthday', '2') === (string)$number ? ' selected' : '' ?>><?= $number ?></option><?php endfor; ?></select></label>
    <label>Time<select name="hour"><?php for ($hour = 0; $hour < 24; $hour++): ?><option value="<?= $hour ?>"<?= $typed('hour', '7') === (string)$hour ? ' selected' : '' ?>><?= sprintf('%02d:00', $hour) ?></option><?php endfor; ?></select></label></div>
  <label>Send to <span>(put a space between addresses)</span><input name="emails" maxlength="1000" required inputmode="email" autocomplete="off" spellcheck="false" value="<?= e($typed('emails')) ?>"></label>
  <p>A new address must confirm by email before it gets any report.</p>
  <label class="check"><input type="checkbox" name="attach_pdf" value="1" checked> Attach the PDF</label>
  <button class="lg"><?= icon('check') ?>Start sending</button></form><?php endif; ?>
</div>
