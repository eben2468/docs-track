<?php
/**
 * Notes attached to the document, with a form for the department holding it. Rendered by show.php.
 *
 * @var array<string, mixed> $document
 * @var list<array<string, mixed>> $notes Oldest first
 * @var array<string, bool> $can
 */
?>
<div class="card shadow-sm mb-4" id="notes">
    <div class="card-header bg-body d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Notes</h2>
        <span class="badge text-bg-light border"><?= count($notes) ?></span>
    </div>
    <?php if ($notes === []): ?>
        <div class="card-body small text-body-secondary">No notes.</div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($notes as $n): ?>
                <li class="list-group-item">
                    <div class="small text-body-secondary mb-1"><strong><?= e($n['user_name']) ?></strong> (<?= e($n['department_name']) ?>) · <?= time_ago($n['created_at']) ?></div>
                    <div class="text-prewrap text-break"><?= e($n['body']) ?></div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($can['edit']): ?>
        <div class="card-footer bg-body">
            <form method="post" action="<?= e(url("/documents/{$document['id']}/notes")) ?>" novalidate>
                <?= csrf_field() ?>
                <label for="note_body" class="form-label small mb-1">Add a note</label>
                <textarea class="form-control<?= invalid('note_body') ?>" id="note_body" name="note_body" rows="3" required
                          maxlength="<?= e(\App\Services\DocumentNoteService::MAX_LENGTH) ?>" aria-describedby="noteBodyHelp"><?= e(old('note_body')) ?></textarea>
                <?= feedback('note_body') ?>
                <div id="noteBodyHelp" class="form-text">Stays with the document for every department it goes to. Notes cannot be edited or removed.</div>
                <button class="btn btn-sm btn-outline-primary mt-2" type="submit"><i class="bi bi-chat-left-text" aria-hidden="true"></i> Add note</button>
            </form>
        </div>
    <?php endif; ?>
</div>
