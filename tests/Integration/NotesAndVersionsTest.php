<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\Attachment;
use App\Models\DocumentNote;
use App\Models\User;
use App\Services\DocumentNoteService;
use App\Services\DocumentService;
use App\Services\MovementService;
use App\Services\ServiceException;
use App\Services\SettingService;
use App\Services\UploadService;
use Tests\DatabaseTestCase;

/**
 * Notes attached to documents, and signed/updated copies of attached files.
 */
final class NotesAndVersionsTest extends DatabaseTestCase
{
    private int $bur;

    /** @var array<string, mixed> */
    private array $regUser;

    /** @var array<string, mixed> */
    private array $burUser;

    private DocumentService $documents;

    private int $docId;

    protected function setUp(): void
    {
        parent::setUp();
        SettingService::flushCache();

        $reg = $this->createDepartment('REG', 'Registry');
        $this->bur = $this->createDepartment('BUR', 'Bursary');
        $this->db->execute("INSERT INTO document_types (name, sla_days) VALUES ('Memo', 3)");
        $typeId = $this->db->lastInsertId();
        $this->regUser = $this->createUser('reg', $reg);
        $this->burUser = $this->createUser('bur', $this->bur);

        // Records uploads without touching the disk.
        $uploads = new class extends UploadService {
            public function validate(array $files, int $maxMegabytes): array
            {
                return [];
            }

            public function store(array $file): array
            {
                return [
                    'original_name' => $file['name'],
                    'stored_path' => '2026/01/' . bin2hex(random_bytes(16)) . '.pdf',
                    'mime_type' => 'application/pdf',
                    'size_bytes' => $file['size'],
                ];
            }
        };
        $this->documents = new DocumentService(uploads: $uploads);
        $this->docId = $this->documents->register([
            'title' => 'Contract', 'document_type_id' => $typeId, 'reference_no' => null, 'description' => null,
            'priority' => 'normal', 'confidentiality' => 'normal', 'format' => 'digital', 'pages' => null,
        ], [$this->file('contract.pdf')], $this->regUser);
    }

    public function testHolderAddsANoteAndOthersCannot(): void
    {
        (new DocumentNoteService())->add($this->docId, "  Please check page 2.\nThanks  ", $this->regUser);

        $notes = (new DocumentNote())->forDocument($this->docId);
        $this->assertCount(1, $notes);
        $this->assertSame("Please check page 2.\nThanks", $notes[0]['body']);
        $this->assertSame('Registry', $notes[0]['department_name']);

        $this->assertRefused(fn () => (new DocumentNoteService())->add($this->docId, 'Hi', $this->burUser));
        $this->assertRefused(fn () => (new DocumentNoteService())->add($this->docId, '   ', $this->regUser));
    }

    public function testNoteWrittenWhileSendingIsSavedOnlyIfTheSendSucceeds(): void
    {
        $movements = new MovementService();
        $input = ['to_department_id' => $this->bur, 'note' => 'For your signature', 'document_note' => 'Sign on page 3.'];

        $movements->send($this->docId, $input, $this->regUser);

        $this->assertSame(['Sign on page 3.'], array_column((new DocumentNote())->forDocument($this->docId), 'body'));
        $this->assertRefused(fn () => $movements->send($this->docId, $input, $this->regUser));
        $this->assertRefused(fn () => (new DocumentNoteService())->add($this->docId, 'In transit', $this->regUser));
        $this->assertCount(1, (new DocumentNote())->forDocument($this->docId));
    }

    public function testReceivingDepartmentUploadsASignedCopyAndTheOriginalIsKept(): void
    {
        $original = (new Attachment())->groupedForDocument($this->docId, false)[0];
        $movements = new MovementService();
        $movements->send($this->docId, ['to_department_id' => $this->bur, 'note' => 'Please sign'], $this->regUser);

        $this->assertRefused(fn () => $this->sign((int) $original['id'], $this->burUser), 'not received yet');
        $movements->receive($this->docId, $this->burUser, null);
        $this->assertRefused(fn () => $this->sign((int) $original['id'], $this->regUser), 'no longer the holder');
        $signedId = $this->sign((int) $original['id'], $this->burUser);

        $files = (new Attachment())->groupedForDocument($this->docId, false);
        $this->assertCount(1, $files, 'Still one file, with two copies');
        $this->assertSame([$signedId, 2], [(int) $files[0]['id'], $files[0]['version']]);
        $this->assertSame([(int) $original['id']], array_map('intval', array_column($files[0]['earlier'], 'id')));
        $this->assertSame(1, (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM audit_logs WHERE action = 'attachment.version_uploaded' AND document_id = ?",
            [$this->docId]
        ));
    }

    public function testOnlyTheLatestCopyCanBeReplaced(): void
    {
        $first = (int) (new Attachment())->groupedForDocument($this->docId, false)[0]['id'];
        $second = $this->sign($first, $this->regUser);

        $this->assertRefused(fn () => $this->sign($first, $this->regUser), 'stale copy');
        $third = $this->sign($second, $this->regUser);

        $file = (new Attachment())->groupedForDocument($this->docId, false)[0];
        $this->assertSame($third, (int) $file['id']);
        $this->assertSame([$second, $first], array_map('intval', array_column($file['earlier'], 'id')));
    }

    public function testHidingTheNewestCopyMakesTheEarlierOneCurrentAgain(): void
    {
        $attachments = new Attachment();
        $first = (int) $attachments->groupedForDocument($this->docId, false)[0]['id'];
        $second = $this->sign($first, $this->regUser);
        $attachments->update($second, ['is_hidden' => 1]);

        $file = $attachments->groupedForDocument($this->docId, false)[0];
        $this->assertSame($first, (int) $file['id']);
        $this->assertSame([], $file['earlier'], 'Hidden copy is not revealed');
        $this->assertSame([$second], array_map('intval', array_column($attachments->groupedForDocument($this->docId, true)[0]['earlier'], 'id')));

        $this->sign($first, $this->regUser);
        $this->assertSame(3, $attachments->groupedForDocument($this->docId, false)[0]['version']);
    }

    /**
     * @param array<string, mixed> $user
     */
    private function sign(int $attachmentId, array $user): int
    {
        return $this->documents->addAttachmentVersion($attachmentId, [$this->file('contract-signed.pdf')], $user);
    }

    private function assertRefused(callable $action, string $message = ''): void
    {
        try {
            $action();
        } catch (ServiceException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected the action to be refused. ' . $message);
    }

    /**
     * @return array{name: string, tmp_name: string, error: int, size: int}
     */
    private function file(string $name): array
    {
        return ['name' => $name, 'tmp_name' => '', 'error' => UPLOAD_ERR_OK, 'size' => 10];
    }

    /**
     * @return array<string, mixed>
     */
    private function createUser(string $key, int $departmentId): array
    {
        $this->db->execute(
            'INSERT INTO users (staff_id, username, full_name, email, password_hash, role, department_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
            ["T-$key", "t-$key", ucfirst($key) . ' User', "$key@test.local", 'x', 'staff', $departmentId]
        );

        return (new User())->find($this->db->lastInsertId());
    }
}
