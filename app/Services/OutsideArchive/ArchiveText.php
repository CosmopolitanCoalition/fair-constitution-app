<?php

namespace App\Services\OutsideArchive;

/**
 * W-1114. The sentences of the archive. The rows keep only a code, because the reader works in the
 * background: the sentence is made when a person reads it, in the language of that person.
 */
final class ArchiveText
{
    /** Why a whole export file was not read, or why the read stopped. */
    public static function reason(?string $code): ?string
    {
        return match ($code) {
            null, '' => null,
            'gone' => __('The export file is no longer on this box. Send it again.'),
            'not_zip' => __('This is not a zip file that can be read. Send the file exactly as the platform gave it.'),
            'too_many' => __('The export holds more files than this box reads.'),
            'unsafe_name' => __('The zip holds a file name that points outside the zip. Nothing was read. Ask the platform for a new export.'),
            'locked' => __('The zip needs a password. Unpack it on your computer and make a new zip without a password.'),
            'damaged' => __('A file of the export is damaged. Download the export again and send it again.'),
            'wrong_form' => __('This export is in a form that this box cannot read. Ask the platform for the export again and choose the form JSON.'),
            'no_posts' => __('No posts were found in this file. Check that it is the export of the platform you chose.'),
            'no_own_posts' => __('This file holds only private messages. They were left out, because you did not choose to bring them in.'),
            'no_space' => __('There is not enough free space on the disk for the pictures and videos. Free some space, then go on.'),
            default => __('The read stopped with an error. You can go on from the same place.'),
        };
    }

    /** Why one post or one file did not come in. */
    public static function problem(string $code, string $where): string
    {
        return match ($code) {
            'no_date' => __(':where: the post has no date that can be read.', ['where' => $where]),
            'too_large' => __(':where: the post is too large.', ['where' => $where]),
            'kind' => __(':where: this kind of file is not kept.', ['where' => $where]),
            'file' => __(':where: the file could not be read.', ['where' => $where]),
            default => __(':where: it could not be saved.', ['where' => $where]),
        };
    }
}
