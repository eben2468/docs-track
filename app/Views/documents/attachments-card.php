<?php
/**
 * Attached files: view, download, upload a signed/updated copy, earlier copies. Rendered by show.php.
 *
 * @var array<string, mixed> $document
 * @var list<array<string, mixed>> $attachments Current version of each file, with 'version' and 'earlier'
 * @var array<string, bool> $can
 * @var int $maxUploadMb
 */
$accept = '.pdf,.jpg,.jpeg,.png,.docx,.xlsx';
$humanSize = static function (int $bytes): string {
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
};
$meta = static function (array $a) use ($humanSize): string {
    return e($humanSize((int) $a['size_bytes'])) . ' · ' . e($a['uploaded_by_name']) . ' · ' . e(format_datetime($a['created_at'], 'j M Y, H:i'))
        . ((int) $a['is_hidden'] === 1 ? ' <span class="badge text-bg-secondary ms-1">Hidden</span>' : '');
};
$visibilityForm = static function (array $a): string {
    $hidden = (int) $a['is_hidden'] === 1;
    $label = $hidden ? 'Unhide' : 'Hide';

    return '<form method="post" action="' . e(url("/attachments/{$a['id']}/visibility")) . '" data-confirm="'
        . ($hidden ? 'Make this attachment visible again?' : 'Hide this attachment from everyone except administrators? The file is kept.')
        . '" data-confirm-button="' . $label . '">' . csrf_field()
        . '<input type="hidden" name="hidden" value="' . ($hidden ? '0' : '1') . '">'
        . '<button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi ' . ($hidden ? 'bi-eye' : 'bi-eye-slash') . '" aria-hidden="true"></i> '
        . $label . '<span class="visually-hidden"> ' . e($a['original_name']) . '</span></button></form>';
};
?>
<div class="card shadow-sm mb-4" id="attachments">
    <div class="card-header bg-body d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Attachments</h2>
        <span class="badge text-bg-light border"><?= count($attachments) ?></span>
    </div>
    <?php if ($attachments === []): ?>
        <div class="card-body small text-body-secondary">No attachments.</div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($attachments as $a):
                $aid = (int) $a['id'];
                $hidden = (int) $a['is_hidden'] === 1;
                $icon = match (true) {
                    str_contains($a['mime_type'], 'pdf') => 'file-earmark-pdf',
                    str_starts_with($a['mime_type'], 'image/') => 'file-earmark-image',
                    str_contains($a['mime_type'], 'spreadsheet') => 'file-earmark-spreadsheet',
                    default => 'file-earmark-word',
                }; ?>
                <li class="list-group-item<?= $hidden ? ' bg-body-tertiary' : '' ?>">
                    <div class="d-flex gap-2">
                        <i class="bi bi-<?= $icon ?> fs-5 text-body-secondary" aria-hidden="true"></i>
                        <div class="flex-grow-1 min-w-0">
                            <a class="text-break" href="<?= e(url("/attachments/$aid/view")) ?>"><?= e($a['original_name']) ?></a>
                            <?php if ($a['version'] > 1): ?><span class="badge text-bg-success ms-1">Copy <?= e($a['version']) ?></span><?php endif; ?>
                            <div class="small text-body-secondary"><?= $meta($a) ?></div>
                            <div class="d-flex flex-wrap gap-2 mt-2">
                                <a class="btn btn-sm btn-outline-primary" href="<?= e(url("/attachments/$aid/view")) ?>">
                                    <i class="bi bi-eye" aria-hidden="true"></i> View<span class="visually-hidden"> <?= e($a['original_name']) ?></span></a>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= e(url("/attachments/$aid/download")) ?>">
                                    <i class="bi bi-download" aria-hidden="true"></i> Download<span class="visually-hidden"> <?= e($a['original_name']) ?></span></a>
                                <?php if ($can['edit'] && !$hidden): ?>
                                    <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="collapse" data-bs-target="#newCopy<?= $aid ?>"
                                            aria-expanded="false" aria-controls="newCopy<?= $aid ?>">
                                        <i class="bi bi-pen" aria-hidden="true"></i> Upload signed copy<span class="visually-hidden"> of <?= e($a['original_name']) ?></span></button>
                                <?php endif; ?>
                                <?php if ($can['manageHidden']): ?><?= $visibilityForm($a) ?><?php endif; ?>
                            </div>
                            <?php if ($can['edit'] && !$hidden): ?>
                                <div class="collapse" id="newCopy<?= $aid ?>">
                                    <form class="pt-3" method="post" action="<?= e(url("/attachments/$aid/versions")) ?>" enctype="multipart/form-data">
                                        <?= csrf_field() ?>
                                        <label for="new_copy_<?= $aid ?>" class="form-label small mb-1">Choose the signed or updated file</label>
                                        <div class="input-group input-group-sm">
                                            <input type="file" class="form-control" id="new_copy_<?= $aid ?>" name="new_copy" accept="<?= e($accept) ?>" required>
                                            <button class="btn btn-success" type="submit"><i class="bi bi-upload" aria-hidden="true"></i> Upload</button>
                                        </div>
                                        <div class="form-text">It becomes the current copy. The earlier copy is kept. A scan or photo of the signed page also works. Up to <?= e($maxUploadMb) ?> MB.</div>
                                    </form>
                                </div>
                            <?php endif; ?>
                            <?php if ($a['earlier'] !== []): ?>
                                <details class="small mt-2">
                                    <summary>Earlier copies (<?= count($a['earlier']) ?>)</summary>
                                    <ul class="list-unstyled mb-0">
                                        <?php foreach ($a['earlier'] as $old): ?>
                                            <li class="pt-2">
                                                Copy <?= e($old['version']) ?>:
                                                <a class="text-break" href="<?= e(url("/attachments/{$old['id']}/view")) ?>"><?= e($old['original_name']) ?></a>
                                                <div class="text-body-secondary"><?= $meta($old) ?></div>
                                                <?php if ($can['manageHidden']): ?><?= $visibilityForm($old) ?><?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </details>
                            <?php endif; ?>
                        </div>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($can['edit']): ?>
        <div class="card-footer bg-body">
            <form method="post" action="<?= e(url("/documents/{$document['id']}/attachments")) ?>" enctype="multipart/form-data" novalidate>
                <?= csrf_field() ?>
                <label for="attachments_input" class="form-label small mb-1">Add another file</label>
                <div class="input-group input-group-sm has-validation">
                    <input type="file" class="form-control<?= invalid('attachments') ?>" id="attachments_input" name="attachments[]" multiple accept="<?= e($accept) ?>">
                    <button class="btn btn-outline-primary" type="submit"><i class="bi bi-upload" aria-hidden="true"></i> Upload</button>
                    <?= feedback('attachments') ?>
                </div>
                <div class="form-text">PDF, JPG, PNG, DOCX, XLSX · up to <?= e(\App\Services\UploadService::MAX_FILES) ?> files, <?= e($maxUploadMb) ?> MB each.</div>
            </form>
        </div>
    <?php elseif ($can['receive']): ?>
        <div class="card-footer bg-body small text-body-secondary">You can view these files now. Receive the document to upload a signed copy or add a note.</div>
    <?php endif; ?>
</div>
