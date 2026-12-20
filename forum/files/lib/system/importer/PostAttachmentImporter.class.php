<?php

namespace forum\system\importer;

use forum\data\post\Post;
use forum\data\post\PostEditor;
use wcf\data\attachment\Attachment;
use wcf\data\object\type\ObjectTypeCache;
use wcf\system\bbcode\BBCodeParser;
use wcf\system\html\input\HtmlInputProcessor;
use wcf\system\importer\AbstractAttachmentImporter;

/**
 * Imports attachments of posts.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class PostAttachmentImporter extends AbstractAttachmentImporter
{
    use TForumImporter;

    public function __construct()
    {
        $this->objectTypeID = ObjectTypeCache::getInstance()->getObjectTypeIDByName(
            'com.woltlab.wcf.attachment.objectType',
            Post::OBJECT_TYPE
        );
    }

    #[\Override]
    public function import($oldID, array $data, array $additionalData = [])
    {
        $data['objectID'] = $this->getNewID('com.woltlab.wbb.post', $data['objectID'] ?? null);
        if (!$data['objectID']) {
            return 0;
        }

        $attachmentID = parent::import($oldID, $data, $additionalData);
        if (!\ctype_digit((string)$oldID) || !(int)$oldID || $attachmentID == $oldID) {
            return $attachmentID;
        }

        // A missing file returns 0. Keep the original reference unless it
        // would display an unrelated target attachment. Core renders 0 as unavailable.
        if (!$attachmentID && !(new Attachment($oldID))->attachmentID) {
            return 0;
        }

        $post = new Post($data['objectID']);
        $message = self::replaceAttachmentID($post->message, (int)$oldID, (int)$attachmentID, (bool)$post->enableHtml);
        if ($message !== $post->message) {
            (new PostEditor($post))->update(['message' => $message]);
        }

        return $attachmentID;
    }

    /**
     * Replaces the references to an attachment in both forms a message can
     * contain, BBCode (`[attach]1[/attach]`, `[attach=1,…]`) and the HTML
     * metacode of WoltLab Suite 5.2 and newer.
     *
     * Unlike the Core's `fixEmbeddedAttachments()`, this does not stop after the
     * BBCode form, and it only matches the exact ID (`1` but not `10`).
     */
    public static function replaceAttachmentID(string $message, int $oldID, int $newID, bool $isHtml = true): string
    {
        $parser = BBCodeParser::getInstance();
        $sources = $parser->getSourceBBCodes();
        $protected = [];
        $protect = static function (string $code) use (&$protected): string {
            $key = 'plenum-' . \bin2hex(\random_bytes(12));
            // A code element can itself contain an already protected BBCode.
            $protected[$key] = \strtr($code, $protected);

            return $key;
        };
        // Source BBCodes can span multiple HTML nodes. Consume text up to
        // the next bracket in one step, even for megabyte-sized code samples.
        $names = \array_map(static fn(string $name) => \preg_quote($name, '~'), $sources);
        $text = \preg_replace_callback(
            '~\[(' . \implode('|', $names) . ')(?:=[^\]]*)?\](?:[^\[]++|\[(?!/\1\]))*+\[/\1\]~i',
            static fn(array $match) => $protect($match[0]),
            $message
        );
        $changed = false;
        if ($isHtml && \strpbrk($text, '<&') !== false) {
            [$text, $changed] = self::replaceHtml($text, $oldID, $newID, $sources, $protect);
        }

        // Ignore HTML attributes but allow inline formatting around a numeric body.
        $skip = $isHtml ? '<[^<>]+>(*SKIP)(*F)|' : '';
        $body = $isHtml ? '(?:=0?)?\](?:<[^<>]+>)*' : '=?\]';
        $end = $isHtml ? '(?:<[^<>]+>)*\[/attach\]' : '\[/attach\]';
        $result = \preg_replace(
            '~' . $skip . '\[attach' . $body . '\K0*' . $oldID . '(?=' . $end . ')~i',
            (string)$newID,
            $text
        );
        // Do not scan the rest of the message for a closing tag on every match.
        $lastClose = \strripos($result, '[/attach]');
        $result = \preg_replace_callback(
            '~' . $skip . '\[attach=\K(\'?)0*' . $oldID . '\1(,[^\]]*)?(?=\])~i',
            static function (array $match) use ($parser, $newID, $lastClose): string {
                if ($lastClose === false || $match[0][1] >= $lastClose) {
                    return $match[0][0];
                }

                $match = \array_column($match, 0);
                $attributes = $parser->buildTagAttributes($match[0]);
                if (!$parser->isValidTag(['name' => 'attach', 'attributes' => $attributes])) {
                    return $match[0];
                }

                // Core would treat a lone, unquoted zero as an absent attribute
                // and use the body as a different attachment ID.
                $quote = $newID ? $match[1] : "'";

                return $quote . $newID . $quote . ($match[2] ?? '');
            },
            $result,
            flags: \PREG_OFFSET_CAPTURE
        );

        return $changed || $result !== $text ? \strtr($result, $protected) : $message;
    }

    /**
     * Read the Core's HTML without applying the post rebuild or its filters.
     *
     * @param string[] $sources
     * @param callable(string): string $protect
     * @return array{string, bool}
     */
    private static function replaceHtml(string $text, int $oldID, int $newID, array $sources, callable $protect): array
    {
        $changed = false;
        $processor = new HtmlInputProcessor();
        $processor->processIntermediate($text);
        $nodes = $processor->getHtmlInputNodeProcessor();
        foreach ($nodes->getXPath()->query('//pre | //code | //kbd | //woltlab-metacode | //img[@data-attachment-id]') as $node) {
            $name = $node->nodeName === 'woltlab-metacode' ? \strtolower($node->getAttribute('data-name')) : $node->nodeName;
            if ($name === 'kbd' || $name === 'pre' || \in_array($name, $sources, true)) {
                $node->replaceWith($protect($node->ownerDocument->saveHTML($node)));
            } elseif ($name === 'attach') {
                $attributes = $nodes->parseAttributes($node->getAttribute('data-attributes'));
                // The Core falls back to the body for absent or malformed attribute lists.
                $id = $attributes === [] ? $node->textContent : $attributes[0];
                if (!\is_bool($id) && \ctype_digit((string)$id) && (int)$id === $oldID) {
                    $attributes[0] = $newID;
                    $encoded = \json_encode($attributes);
                    if ($encoded !== false) {
                        $node->setAttribute('data-attributes', \base64_encode($encoded));
                        $changed = true;
                    }
                }
            } elseif (
                $node->nodeName === 'img'
                && \preg_match('~\bwoltlabAttachment\b~', $node->getAttribute('class'))
                && (int)$node->getAttribute('data-attachment-id') === $oldID
            ) {
                if ($newID) {
                    $node->setAttribute('data-attachment-id', (string)$newID);
                } else {
                    $node->replaceWith('[attach]0[/attach]');
                }
                $changed = true;
            }
        }

        return [$processor->getHtml(), $changed];
    }
}
