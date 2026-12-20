<?php

use forum\data\post\Post;
use forum\system\worker\PostRebuildDataWorker;
use wcf\data\attachment\Attachment;
use wcf\data\object\type\ObjectTypeCache;
use wcf\system\exporter\WBB4xExporter;
use wcf\system\importer\ImportHandler;
use wcf\system\WCF;

/** Run after the 5.2 import, with target attachments 1, 2 and 3 already taken. */
function checkImportFiles(PDO $pdo): void
{
    // Keep the 5.2 source intact. Only model the columns used by the 6.1 attachment exporter.
    $pdo->exec("CREATE TABLE wcf8_package AS SELECT 'com.woltlab.wcf' AS package, '6.1.0' AS packageVersion");
    $pdo->exec("CREATE TABLE wcf8_object_type_definition AS
        SELECT 1 AS definitionID, 'com.woltlab.wcf.attachment.objectType' AS definitionName");
    $pdo->exec("CREATE TABLE wcf8_object_type AS
        SELECT 1 AS definitionID, 1 AS objectTypeID, 'com.woltlab.wbb.post' AS objectType");
    $pdo->exec('CREATE TABLE wcf8_attachment (
        attachmentID INT PRIMARY KEY, objectTypeID INT, objectID INT, fileID INT, userID INT,
        downloads INT DEFAULT 0, lastDownloadTime INT DEFAULT 0, uploadTime INT DEFAULT 0, showOrder INT DEFAULT 0
    )');
    $pdo->exec('CREATE TABLE wcf8_file (
        fileID INT PRIMARY KEY, filename VARCHAR(255), fileHash CHAR(64), fileExtension VARCHAR(10)
    )');
    // Missing file row, missing bytes, NULL file ID, temporary upload, other type, valid file.
    $pdo->exec('INSERT INTO wcf8_attachment (attachmentID, objectTypeID, objectID, fileID) VALUES
        (1, 1, 61, 71), (2, 1, 61, 72), (3, 1, 61, NULL), (4, 1, NULL, 74), (5, 2, 61, 74), (61, 1, 61, 74)');
    $source = WCF::getSession()->getVar('importData');
    $hash = hash('sha256', 'readable');
    $pdo->prepare("INSERT INTO wcf8_file VALUES (72, 'missing.txt', ?, 'bin'), (74, 'readable.txt', ?, 'bin')")
        ->execute([hash('sha256', 'missing'), $hash]);
    $directory = $source['fileSystemPath'] . '/_data/private/files/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2);
    mkdir($directory, 0777, true);
    file_put_contents($directory . '/74-' . $hash . '.bin', 'readable');

    $postID = ImportHandler::getInstance()->getImporter('com.woltlab.wbb.post')->import(61, [
        'threadID' => 1,
        'message' => '[attach]1[/attach] [attach]2[/attach] [attach]3[/attach] [attach]61[/attach]',
    ]);
    $exporter = new WBB4xExporter();
    $exporter->setData(
        $source['dbHost'], $source['dbUser'], $source['dbPassword'], $source['dbName'], 'wcf8_', $source['fileSystemPath'], []
    );
    $exporter->init();
    check((int)$exporter->countPostAttachments() === 4, '6.1 counts all attached post files, including missing ones');
    $message = static fn (): string => targetRow('forum1_post', 'postID', $postID)['message'];
    $exporter->exportPostAttachments(0, 2);
    check(
        $message() === '[attach]0[/attach] [attach]0[/attach] [attach]3[/attach] [attach]61[/attach]',
        '6.1 handles missing file records and missing bytes on the first page'
    );
    $exporter->exportPostAttachments(2, 1);
    check(
        $message() === '[attach]0[/attach] [attach]0[/attach] [attach]0[/attach] [attach]61[/attach]'
            && !targetRow('wcf1_attachment', 'attachmentID', 61),
        '6.1 processes a page containing only a NULL file ID without advancing to the next attachment'
    );
    $exporter->exportPostAttachments(3, 1);
    $attachment = new Attachment(61);
    check(
        $attachment->attachmentID && (int)$attachment->objectID === (int)$postID
            && file_get_contents($attachment->getLocation()) === 'readable',
        '6.1 copies the final valid file to the imported post'
    );

    runWorker(PostRebuildDataWorker::class);
    $statement = WCF::getDB()->prepare('SELECT embeddedObjectID FROM wcf1_message_embedded_object
                                       WHERE messageObjectTypeID = ? AND messageID = ?');
    $messageTypeID = ObjectTypeCache::getInstance()->getObjectTypeIDByName('com.woltlab.wcf.message', Post::OBJECT_TYPE);
    $statement->execute([$messageTypeID, $postID]);
    check(
        array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)) === [61],
        'Only the valid 6.1 attachment is registered after rebuilding posts'
    );
}
