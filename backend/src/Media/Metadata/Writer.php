<?php

declare(strict_types=1);

namespace App\Media\Metadata;

use App\Event\Media\WriteMetadata;
use JamesHeinrich\GetID3\WriteTags;
use RuntimeException;

final class Writer
{
    public function __invoke(WriteMetadata $event): void
    {
        $path = $event->getPath();

        $metadata = $event->getMetadata();

        $tagwriter = new WriteTags();
        $tagwriter->filename = $path;
        $tagwriter->overwrite_tags = true;
        $tagwriter->tag_encoding = 'UTF8';
        $tagwriter->remove_other_tags = true;

        $pathExt = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $tagFormats = match ($pathExt) {
            'mp3', 'mp2', 'mp1', 'riff' => ['id3v1', 'id3v2.3'],
            'mpc' => ['ape'],
            'flac' => ['metaflac'],
            'real' => ['real'],
            'ogg' => ['vorbiscomment'],
            default => null,
        };

        if (null === $tagFormats) {
            throw new RuntimeException('Cannot write tag formats based on file type.');
        }

        $tagwriter->tagformats = $tagFormats;

        $writeTags = $metadata->getKnownTags();

        // The media's extra metadata always lists every cue/fade key, unset ones as null:
        // write only the keys that have a value.
        $extraTags = array_filter(
            $metadata->getExtraTags(),
            static fn($value) => null !== $value && '' !== $value && !is_array($value)
        );

        // ID3v2 user text frames (TXXX) must each be ['description' => ..., 'data' => ...].
        // Passing the key => value map as one value failed every MP3 write with
        // "ID3v2 TXXX data is not properly structured": only the ID3v1 tag was written
        // and the file kept its old ID3v2 title (station 1 media 5132, 2026-12-31).
        $id3v2Txxx = null;

        if (!empty($extraTags)) {
            if (in_array('id3v2.3', $tagFormats, true)) {
                $id3v2Txxx = [];
                foreach ($extraTags as $tagName => $tagValue) {
                    $id3v2Txxx[] = [
                        'description' => (string)$tagName,
                        'data' => (string)$tagValue,
                    ];
                }
            } elseif (!empty(array_intersect(['vorbiscomment', 'metaflac'], $tagFormats))) {
                // GetID3 requires all tags for vorbiscomment & metaflac to have string values
                // so we explicitly need to convert the extra tags into a multiline string
                $writeTags['text'] = implode(PHP_EOL, $extraTags);
            } else {
                $writeTags['text'] = $extraTags;
            }
        }

        $artContents = $metadata->getArtwork();
        if (null !== $artContents) {
            $writeTags['attached_picture'] = [
                'encodingid' => 0, // ISO-8859-1; 3=UTF8 but only allowed in ID3v2.4
                'description' => 'cover art',
                'data' => $artContents,
                'picturetypeid' => 0x03,
                'mime' => 'image/jpeg',
            ];
        }

        // All ID3 tags have to be written as ['key' => ['value']] (i.e. with "value" at position 0).
        $tagData = array_map(function ($tagValue) {
            return [$tagValue];
        }, $writeTags);

        if (null !== $id3v2Txxx) {
            // Already a list of frames: not wrapped like the other tags.
            $tagData['text'] = $id3v2Txxx;
        }

        $tagwriter->tag_data = $tagData;
        $tagwriter->WriteTags();

        if (!empty($tagwriter->errors) || !empty($tagwriter->warnings)) {
            $messages = array_merge($tagwriter->errors, $tagwriter->warnings);

            throw new RuntimeException(implode(', ', $messages));
        }
    }
}
