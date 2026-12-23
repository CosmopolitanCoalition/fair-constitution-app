<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\CaseFiling;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Work row W-0936: a photo or a file with evidence or a brief. The one owner of the table
 * case_filing_attachments and of the files under case-filings/ on the private disk.
 *
 *   Which filings   evidence (F-ADV-003) and a brief (F-ADV-004). One file a filing.
 *   Which files     a picture (a phone camera gives JPEG or HEIC), a PDF, or plain text. The kind is
 *                   read from the bytes of the file, never from its name. A page or a script is
 *                   refused, so a file of the docket cannot act in the browser of a reader.
 *   The steps       hold() takes the upload before the form is filed and puts it in a waiting
 *                   folder. The form handler calls attach() inside the transaction of the filing:
 *                   the file moves under its case and its row is written. A filing that is refused
 *                   leaves nothing: discard() removes the waiting file.
 *   The record      the record of the filing keeps the name, the kind, the size and the SHA-256 of
 *                   the file (the audit payload). The docket is append-only; so is this table.
 *   Who reads       the docket of a case is public, and so is a file on it.
 *   Demo mode       the row is a real write. It leaves with the demo session like every other
 *                   demo write (deleted_at); purge() then removes its file from the disk.
 */
class FilingAttachments
{
    /** The forms that take a file. */
    public const FORMS = ['F-ADV-003', 'F-ADV-004'];

    /** The kinds of file the docket takes, with the ending each is stored under. */
    public const KINDS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'image/heic' => 'heic', 'image/heif' => 'heif',
        'application/pdf' => 'pdf', 'text/plain' => 'txt',
    ];

    /** The kinds a browser shows in the page. Every other kind is offered as a download. */
    private const SHOWN = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];

    private const DISK = 'local';

    private const DIR = 'case-filings';

    /** The most megabytes of one file when the box sets no limit of its own. */
    private const DEFAULT_MB = 25;

    /** The most bytes of one file: the limit of the box, and never more than PHP takes in one upload. */
    public function maxBytes(): int
    {
        $set = (int) config('cga.filing_attachment_max_mb', 0);
        $limit = ($set > 0 ? $set : self::DEFAULT_MB) * 1048576;
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $php = self::iniBytes((string) ini_get($key));
            if ($php > 0) {
                $limit = min($limit, $php);
            }
        }

        return $limit;
    }

    /**
     * Takes an uploaded file before the form is filed. Returns what the form handler needs.
     * A file the docket does not take throws RuntimeException with one plain sentence.
     *
     * @return array{held: string, name: string, mime: string, bytes: int, sha256: string}
     */
    public function hold(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw new RuntimeException(__('The file did not arrive whole. Send it again.'));
        }
        $bytes = (int) $file->getSize();
        if ($bytes <= 0) {
            throw new RuntimeException(__('The file is empty.'));
        }
        if ($bytes > $this->maxBytes()) {
            throw new RuntimeException(__('The file is too large. The most this box takes is :mb MB.', ['mb' => intdiv($this->maxBytes(), 1048576)]));
        }
        // Read from the bytes of the file. The name and the kind the device sent are not trusted.
        $content = (string) $file->get();
        $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($content));
        if (! isset(self::KINDS[$mime])) {
            throw new RuntimeException(__('The docket takes a picture, a PDF or a plain text file.'));
        }
        $held = self::DIR.'/held/'.Str::uuid().'.'.self::KINDS[$mime];
        Storage::disk(self::DISK)->put($held, $content);

        return [
            'held' => $held,
            'name' => self::cleanName((string) $file->getClientOriginalName(), self::KINDS[$mime]),
            'mime' => $mime,
            'bytes' => $bytes,
            'sha256' => hash('sha256', $content),
        ];
    }

    /** Removes a waiting file whose filing was refused. */
    public function discard(?array $held): void
    {
        if (isset($held['held']) && str_starts_with((string) $held['held'], self::DIR.'/held/')) {
            Storage::disk(self::DISK)->delete((string) $held['held']);
        }
    }

    /**
     * Puts the waiting file with its filing. The form handler calls it inside the transaction of the filing.
     *
     * @param  array{held: string, name: string, mime: string, bytes: int, sha256: string}  $held
     * @return array{id: string, name: string, mime: string, bytes: int, sha256: string} what the record of the filing keeps
     */
    public function attach(CaseFiling $filing, array $held, ?string $userId): array
    {
        $disk = Storage::disk(self::DISK);
        $from = (string) ($held['held'] ?? '');
        $mime = (string) ($held['mime'] ?? '');
        if (! in_array((string) $filing->filing_form, self::FORMS, true)) {
            throw new ConstitutionalViolation(__('A file goes with evidence or with a brief.'), 'Art. IV §4');
        }
        if (! str_starts_with($from, self::DIR.'/held/') || ! isset(self::KINDS[$mime]) || ! $disk->exists($from)) {
            throw new ConstitutionalViolation(__('The file of this filing did not arrive. Send it again.'), 'Art. IV §4');
        }
        // The file that is filed is the file that was taken: the figures are read again from the disk.
        $bytes = (int) $disk->size($from);
        $sha = hash('sha256', (string) $disk->get($from));
        if ($sha !== (string) ($held['sha256'] ?? '')) {
            throw new ConstitutionalViolation(__('The file of this filing changed after it arrived. Send it again.'), 'Art. IV §4');
        }
        $id = (string) Str::uuid();
        $path = self::DIR.'/'.$filing->case_id.'/'.$id.'.'.self::KINDS[$mime];
        $disk->move($from, $path);
        $name = mb_substr((string) ($held['name'] ?? 'file.'.self::KINDS[$mime]), 0, 255);
        DB::table('case_filing_attachments')->insert([
            'id' => $id, 'filing_id' => (string) $filing->id, 'case_id' => (string) $filing->case_id, 'disk' => self::DISK, 'path' => $path,
            'name' => $name, 'mime' => $mime, 'bytes' => $bytes, 'sha256' => $sha, 'uploaded_by_user_id' => $userId, 'created_at' => now(),
        ]);

        return ['id' => $id, 'name' => $name, 'mime' => $mime, 'bytes' => $bytes, 'sha256' => $sha];
    }

    /**
     * The files of some filings of one case, for the docket.
     *
     * @param  list<string>  $filingIds
     * @return array<string, list<array{id: string, name: string, mime: string, bytes: int, image: bool, href: string}>> by filing id
     */
    public function forFilings(string $caseId, array $filingIds): array
    {
        if ($filingIds === []) {
            return [];
        }
        $out = [];
        $rows = DB::table('case_filing_attachments')->where('case_id', $caseId)->whereIn('filing_id', $filingIds)
            ->whereNull('deleted_at')->orderBy('created_at')->get(['id', 'filing_id', 'name', 'mime', 'bytes']);
        foreach ($rows as $row) {
            $out[(string) $row->filing_id][] = [
                'id' => (string) $row->id, 'name' => (string) $row->name, 'mime' => (string) $row->mime, 'bytes' => (int) $row->bytes,
                'image' => str_starts_with((string) $row->mime, 'image/') && in_array((string) $row->mime, self::SHOWN, true),
                'href' => '/cases/'.$caseId.'/attachments/'.$row->id,
            ];
        }

        return $out;
    }

    /** One file of the docket of a case, or null. */
    public function find(string $caseId, string $id): ?object
    {
        return DB::table('case_filing_attachments')->where('id', $id)->where('case_id', $caseId)->whereNull('deleted_at')->first();
    }

    /** Sends the file. A kind the browser shows is shown; every other kind is a download. Never run as a page. */
    public function send(object $row): StreamedResponse
    {
        $disk = Storage::disk((string) $row->disk);
        abort_unless($disk->exists((string) $row->path), 404);
        $shown = in_array((string) $row->mime, self::SHOWN, true);

        return $disk->response((string) $row->path, (string) $row->name, [
            'Content-Type' => (string) $row->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, max-age=300',
        ], $shown ? 'inline' : 'attachment');
    }

    /**
     * Removes from the disk the files of rows that left with a demo session, and waiting files no
     * filing took. A bounded batch, oldest first; each file is one step, so a stop loses nothing.
     *
     * @return array{files: int, held: int}
     */
    public function purge(int $limit = 200): array
    {
        $files = 0;
        $rows = DB::table('case_filing_attachments')->whereNotNull('deleted_at')->whereNull('purged_at')->orderBy('deleted_at')->limit(max(1, $limit))->get(['id', 'disk', 'path']);
        foreach ($rows as $row) {
            Storage::disk((string) $row->disk)->delete((string) $row->path);
            DB::table('case_filing_attachments')->where('id', $row->id)->update(['purged_at' => now()]);
            $files++;
        }
        // A waiting file older than one hour: its request ended with no filing and no discard (a lost connection).
        $held = 0;
        $disk = Storage::disk(self::DISK);
        $old = now()->subHour()->getTimestamp();
        foreach (array_slice($disk->files(self::DIR.'/held'), 0, max(1, $limit)) as $file) {
            if ($disk->lastModified($file) < $old) {
                $disk->delete($file);
                $held++;
            }
        }

        return ['files' => $files, 'held' => $held];
    }

    /** The name a reader sees: the last part of the name the device gave, with no path and no control character. */
    private static function cleanName(string $name, string $ending): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F"\\\\\/:*?<>|]+/u', ' ', basename(str_replace('\\', '/', $name)));
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), " .");

        return $name === '' ? 'file.'.$ending : mb_substr($name, 0, 200);
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || (int) $value <= 0) {
            return 0;
        }
        $unit = strtolower(substr($value, -1));

        return (int) $value * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][$unit] ?? 1);
    }
}
