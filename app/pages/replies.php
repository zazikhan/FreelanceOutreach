<?php
// Replies: the Mailbox layout, showing only people who wrote back, plus lead stage / note / reminder.
if (is_post() && ($parts[1] ?? '') === '') {
    $stages = lead_stages();
    $back = (string)($_POST['back'] ?? '');
    $back = preg_match('/^\?[A-Za-z0-9_=&%.\-+@]*$/', $back) ? $back : '';
    $email = strtolower(post('email'));
    $a = post('action');
    if (!valid_email($email)) { flash('Unknown lead.', 'err'); redirect('/replies' . $back); }
    if ($a === 'stage' && isset($stages[post('stage')])) { lead_set($email, ['lead_stage' => post('stage')]); flash('Stage set to ' . $stages[post('stage')][0] . '.'); }
    elseif ($a === 'note') {
        $d = trim((string)post('remind_on'));
        lead_set($email, ['lead_note' => mb_substr(str_replace("\r\n", "\n", (string)($_POST['note'] ?? '')), 0, 4000), 'remind_on' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null]);
        flash('Note saved.');
    }
    elseif ($a === 'done') { lead_set($email, ['remind_on' => null]); flash('Reminder cleared.'); }
    redirect('/replies' . $back);
}
$REPLIES = true;
include __DIR__ . '/inbox.php';
