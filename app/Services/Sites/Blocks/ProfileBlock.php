<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\TextMarks;

/** Lane sites (W-0748): a profile card: a name, a few lines about the owner and a picture. The owner writes each part. */
class ProfileBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'profile';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $text = trim(TextMarks::plain(is_string($input['text'] ?? null) ? $input['text'] : '', 600));

        return ['name' => $this->line($input, 'name', 120, __('Write a name for the card.')), 'text' => $text, 'file' => $this->file($input, 'file', $ctx)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $file = $data['file'] ?? null;
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) ($data['text'] ?? ''))), fn ($l) => $l !== ''));

        return [
            'name' => (string) ($data['name'] ?? ''),
            'lines' => $lines,
            'picture' => $ctx->hasFile($file) ? $ctx->fileUrl((string) $file) : null,
        ];
    }

    public function files(array $data): array
    {
        return is_string($data['file'] ?? null) ? [$data['file']] : [];
    }
}
