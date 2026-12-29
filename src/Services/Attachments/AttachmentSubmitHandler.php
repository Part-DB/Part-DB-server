<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Services\Attachments;

use App\Entity\Attachments\Attachment;
use App\Entity\Attachments\AttachmentContainingDBElement;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\AttachmentUpload;
use App\Exceptions\AttachmentDownloadException;
use App\Exceptions\AttachmentUploadException;
use App\Services\EntitySystem\EntityConfigRegistry;
use App\Services\InfoProviderSystem\UploadedDocumentStorage;
use App\Settings\SystemSettings\AttachmentsSettings;
use Hshn\Base64EncodedFile\HttpFoundation\File\Base64EncodedFile;
use Hshn\Base64EncodedFile\HttpFoundation\File\UploadedBase64EncodedFile;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\HeaderUtils;
use const DIRECTORY_SEPARATOR;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\MimeTypesInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * This service handles the form submitting of an attachment and handles things like file uploading and downloading.
 */
class AttachmentSubmitHandler
{
    private ?int $max_upload_size_bytes = null;

    /** The maximum length of the original filename (length of the database column) */
    private const MAX_ORIGINAL_FILENAME_LENGTH = 255;

    /** The maximum length of the attachment name in the filename on disk, as most filesystems only allow 255 bytes */
    private const MAX_NAME_PART_LENGTH = 100;

    /** The maximum length of the extension in the filename on disk */
    private const MAX_EXTENSION_LENGTH = 20;

    protected const BLACKLISTED_EXTENSIONS = ['php', 'phtml', 'php2', 'php3', 'ph3', 'php4', 'ph4', 'php5', 'ph5', 'php6', 'php7', 'php8', 'phtm', 'pht', 'phpt', 'pgif', 'inc', 'sh',
        'asp', 'cgi', 'py', 'pl', 'rb', 'lua', 'cfm', 'cfml', 'cfc', 'exe', 'aspx', 'js', 'mjs', 'jsp', 'css', 'jar', 'war', 'ear', 'class',
        'html', 'htm', 'xhtml', 'xhtm', 'xht', 'shtm', 'shtml', 'htaccess', 'htpasswd', 'phar', 'phps',
        'bat', 'cmd', 'ps1', 'vbs', 'vbe', 'hta', 'wsf', 'com', 'scr', 'msi', 'dll',
        'svgz', 'xsl', 'xslt', 'xml', 'xsd', 'rdf', 'mht', 'mhtml', 'wasm', 'webmanifest', 'appcache', ''];

    public function __construct(
        protected AttachmentPathResolver $pathResolver,
        protected HttpClientInterface $httpClient,
        protected MimeTypesInterface $mimeTypes,
        protected FileTypeFilterTools $filterTools,
        protected AttachmentsSettings $settings,
        protected readonly SVGSanitizer $SVGSanitizer,
        private readonly UploadedDocumentStorage $uploadedDocumentStorage,
        private readonly EntityConfigRegistry $entityConfigRegistry,
        private readonly AttachmentReverseSearch $attachmentReverseSearch,
        #[Autowire(env: "bool:ALLOW_ATTACHMENT_DOWNLOADS_FROM_LOCALNETWORK")]
        private readonly bool $allow_local_network_downloads = false,
    )
    {
        if (!$this->allow_local_network_downloads) {
            $this->httpClient = new NoPrivateNetworkHttpClient($this->httpClient);
        }
    }

    /**
     * Check if the extension of the uploaded file is allowed for the given attachment type.
     * Returns true, if the file is allowed, false if not.
     */
    public function isValidFileExtension(AttachmentType $attachment_type, UploadedFile $uploadedFile): bool
    {
        //Only validate if the attachment type has specified a filetype filter:
        if ($attachment_type->getFiletypeFilter() === '') {
            return true;
        }

        return $this->filterTools->isExtensionAllowed(
            $attachment_type->getFiletypeFilter(),
            $uploadedFile->getClientOriginalExtension()
        );
    }

    /**
     * Normalizes the given extension to the form it will have on disk (lowercase ASCII, only [a-z0-9_] chars).
     */
    protected function normalizeExtension(string $extension): string
    {
        return (string) transliterator_transliterate(
            'Any-Latin; Latin-ASCII; [^A-Za-z0-9_] remove; Lower()',
            $extension
        );
    }

    /**
     * Returns the extension under which a file with the given extension can be safely stored.
     * The blacklist is checked against the normalized extension, as this is what ends up on disk. Otherwise, extensions
     * like "p-hp" or "php " would pass the check and become "php" during filename generation.
     */
    protected function getSafeExtension(string $extension): string
    {
        $extension = $this->normalizeExtension($extension);

        return in_array($extension, self::BLACKLISTED_EXTENSIONS, true) ? 'txt' : $extension;
    }

    /**
     * Generates a filename for the given attachment and extension.
     * The filename contains a random id, so every time this function is called you get a unique name.
     *
     * @param Attachment $attachment The attachment that should be used for generating an attachment
     * @param string     $extension  The extension that the new file should have (must only contain chars allowed in paths)
     *
     * @return string the new filename
     */
    public function generateAttachmentFilename(Attachment $attachment, string $extension): string
    {
        $extension = substr($this->normalizeExtension($extension), 0, self::MAX_EXTENSION_LENGTH);

        //Use the (sanatized) attachment name as a filename part
        $safeName = substr((string) transliterator_transliterate(
            'Any-Latin; Latin-ASCII; [^A-Za-z0-9_] remove; Lower()',
            $attachment->getName()
        ), 0, self::MAX_NAME_PART_LENGTH);

        // Generate a 12-character URL-safe random string, which should avoid collisions and prevent from guessing file paths.
        $random = str_replace(['+', '/', '='], ['0', '1', '2'], base64_encode(random_bytes(9)));

        return $safeName.'-'.$random.'.'.$extension;
    }

    /**
     * Generates an (absolute) path to a folder where the given attachment should be stored.
     *
     * @param Attachment $attachment    The attachment that should be used for
     * @param bool       $secure_upload True if the file path should be located in a safe location
     *
     * @return string the absolute path for the attachment folder
     */
    public function generateAttachmentPath(Attachment $attachment, bool $secure_upload = false): string
    {
        $base_path = $secure_upload ? $this->pathResolver->getSecurePath() : $this->pathResolver->getMediaPath();

        //Ensure the attachment has an assigned element
        if (!$attachment->getElement() instanceof AttachmentContainingDBElement) {
            throw new InvalidArgumentException('The given attachment is not assigned to an element! An element is needed to generate a path!');
        }

        $prefix = $this->entityConfigRegistry->findConfigByAttachmentClass($attachment::class)?->getAttachmentFolder()
            ?? throw new InvalidArgumentException('The given attachment class is not known! The passed class was: '.$attachment::class);

        //Build path
        return
            $base_path.DIRECTORY_SEPARATOR //Base path
            .$prefix.DIRECTORY_SEPARATOR.$attachment->getElement()->getID();
    }

    /**
     * Handle submission of an attachment form.
     * This function will move the uploaded file or download the URL file to server, if needed.
     *
     * @param Attachment        $attachment the attachment that should be used for handling
     * @param AttachmentUpload|null  $upload     The upload options DTO. If it is null, it will be tried to get from the attachment option
     *
     * @return Attachment The attachment with the new filename (same instance as passed $attachment)
     *
     * @throws AttachmentDownloadException If the file could not be downloaded
     * @throws AttachmentUploadException   If the given data can not be used as file
     */
    public function handleUpload(Attachment $attachment, ?AttachmentUpload $upload): Attachment
    {
        if ($upload === null) {
            $upload = $attachment->getUpload();
            if ($upload === null) {
                throw new InvalidArgumentException('No upload options given and no upload options set in attachment!');
            }
        }

        $file = $upload->file;

        //If no file was uploaded, but we have base64 encoded data, create a file from it
        if (!$file && $upload->data !== null) {
            if (strlen($upload->data) > $this->getMaximumUserConfiguredUploadSize() * 4 / 3) { //Base64 encoding increases the size of the data by 4/3, so we have to check for that
                throw new AttachmentUploadException(
                    sprintf(
                        'The given base64 data is too big! Maximum size is %.1f MB!',
                        $this->getMaximumUserConfiguredUploadSize() / 1000 / 1000
                    ));
            }

            try {
                $file = new UploadedBase64EncodedFile(new Base64EncodedFile($upload->data), $upload->filename ?? 'base64');
            } catch (FileException $exception) {
                throw new AttachmentUploadException('The given base64 data is invalid: '.$exception->getMessage(), previous: $exception);
            }
        }

        //If a file uploaded to create a part from is referenced, load it now (it is not loaded earlier, as it can be big)
        if (!$file && $upload->data === null && $upload->uploadedDocumentToken !== null) {
            $file = $this->createFileFromUploadedDocument($upload->uploadedDocumentToken, $upload->filename ?? 'file');
        }

        //If no privacy was explicitly requested, keep the current state of the attachment (public for new attachments)
        $secure_attachment = $upload->private ?? $attachment->isSecure();

        //When a file is given then upload it, otherwise check if we need to download the URL
        if ($file instanceof UploadedFile) {
            //Check the file size, to avoid uploading too big files.
            //The file is not necessarily validated as it can also come from an Base64 source
            if ($file->getSize() > $this->getMaximumUserConfiguredUploadSize()) {
                throw new AttachmentUploadException(
                    sprintf(
                        'The uploaded file is too big! Maximum size is %.1f MB!',
                        $this->getMaximumUserConfiguredUploadSize() / 1000 / 1000
                    ));
            }

            $this->upload($attachment, $file, $secure_attachment);
        } elseif ($upload->downloadUrl && $attachment->hasExternal()) {
            $this->downloadURL($attachment, $secure_attachment);
        }

        //Move the attachment files to secure location (and back) if needed
        $this->moveFile($attachment, $secure_attachment);

        //Sanitize the SVG if needed
        $this->sanitizeSVGAttachment($attachment);

        //Rename blacklisted (unsecure) files to a better extension
        $this->renameBlacklistedExtensions($attachment);

        //Set / Unset the master picture attachment / preview image
        $element = $attachment->getElement();
        if ($element instanceof AttachmentContainingDBElement) {
            //Make this attachment the master picture if needed and this was requested
            if ($upload->becomePreviewIfEmpty
                && $element->getMasterPictureAttachment() === null  //Element must not have an preview image yet
                && null === $attachment->getID()                    //Attachment must be null
                && $attachment->isPicture()                         //Attachment must be a picture
            ) {
                $element->setMasterPictureAttachment($attachment);
            }

            //If this attachment is the master picture, but is not a picture anymore, dont use it as master picture anymore
            if ($element->getMasterPictureAttachment() === $attachment && !$attachment->isPicture()) {
                $element->setMasterPictureAttachment(null);
            }
        }

        return $attachment;
    }

    /**
     * Rename attachments with an unsafe extension (meaning files which would be run by a  to a safe one).
     */
    protected function renameBlacklistedExtensions(Attachment $attachment): Attachment
    {
        //We can not do anything on builtins or external ressources
        if ($attachment->isBuiltIn() || !$attachment->hasInternal()) {
            return $attachment;
        }

        //Determine the old filepath
        $old_path = $this->pathResolver->placeholderToRealPath($attachment->getInternalPath());
        if ($old_path === null || $old_path === '' || !file_exists($old_path)) {
            return $attachment;
        }
        $filename = basename($old_path);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);

        //Check if the extension is blacklisted and replace the file extension with txt if needed
        if (in_array($this->normalizeExtension($ext), self::BLACKLISTED_EXTENSIONS, true)) {
            $new_path = $this->generateAttachmentPath($attachment, $attachment->isSecure())
                .DIRECTORY_SEPARATOR.$this->generateAttachmentFilename($attachment, 'txt');

            //Move file to new directory
            $this->moveOrCopyFile($attachment, $old_path, $new_path);

            //Update the attachment
            $attachment->setInternalPath($this->pathResolver->realPathToPlaceholder($new_path));
        }


        return $attachment;
    }

    /**
     * Move the internal copy of the given attachment to a secure location (or back to public folder) if needed.
     *
     * @param Attachment $attachment      the attachment for which the file should be moved
     * @param bool       $secure_location this value determines, if the attachment is moved to the secure or public folder
     *
     * @return Attachment The attachment with the updated internal filepath
     */
    protected function moveFile(Attachment $attachment, bool $secure_location): Attachment
    {
        //We can not do anything on builtins or external ressources
        if ($attachment->isBuiltIn() || !$attachment->hasInternal()) {
            return $attachment;
        }

        //Check if we need to move the file
        if ($secure_location === $attachment->isSecure()) {
            return $attachment;
        }

        //Determine the old filepath
        $old_path = $this->pathResolver->placeholderToRealPath($attachment->getInternalPath());
        if (!file_exists($old_path)) {
            return $attachment;
        }

        $filename = basename((string) $old_path);
        //If the basename is not one of the new unique on, we have to save the old filename
        if (!preg_match('#\w+-\w{13}\.#', $filename)) {
            //Save filename to attachment field
            $attachment->setFilename($attachment->getFilename());
        }

        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $new_path = $this->generateAttachmentPath($attachment, $secure_location)
            .DIRECTORY_SEPARATOR.$this->generateAttachmentFilename($attachment, $ext);

        //Move file to new directory
        $this->moveOrCopyFile($attachment, $old_path, $new_path);

        //Save info to attachment entity
        $new_path = $this->pathResolver->realPathToPlaceholder($new_path);
        $attachment->setInternalPath($new_path);

        return $attachment;
    }

    /**
     * Moves the file of the given attachment to the new path. If other attachments (e.g. of a cloned part) use the same
     * file, it is copied instead, as they would lose their file otherwise.
     */
    private function moveOrCopyFile(Attachment $attachment, string $old_path, string $new_path): void
    {
        $other_users = array_filter(
            $this->attachmentReverseSearch->findAttachmentsByFile(new \SplFileInfo($old_path)),
            static fn (Attachment $other): bool => $other !== $attachment
        );

        $fs = new Filesystem();
        //Ensure that the new path exists
        $fs->mkdir(dirname($new_path));

        if ($other_users === []) {
            $fs->rename($old_path, $new_path);
        } else {
            $fs->copy($old_path, $new_path);
        }
    }

    /**
     * Download the URL set in the attachment and save it on the server.
     *
     * @param bool $secureAttachment True if the file should be moved to the secure attachment storage
     *
     * @return Attachment The attachment with the downloaded copy
     */
    protected function downloadURL(Attachment $attachment, bool $secureAttachment): Attachment
    {
        //Check if we are allowed to download files
        if (!$this->settings->allowDownloads) {
            throw new AttachmentDownloadException('Download of attachments is not allowed!');
        }

        $url = $attachment->getExternalPath();

        $fs = new Filesystem();
        $attachment_folder = $this->generateAttachmentPath($attachment, $secureAttachment);
        $tmp_path = $attachment_folder.DIRECTORY_SEPARATOR.$this->generateAttachmentFilename($attachment, 'tmp');
        $fileHandler = null;

        try {
            $opts = [
                'buffer' => false,
                //Use user-agent and other headers to make the server think we are a browser
                'headers' => [
                    "sec-ch-ua" => "\"Not(A:Brand\";v=\"99\", \"Google Chrome\";v=\"133\", \"Chromium\";v=\"133\"",
                    "sec-ch-ua-mobile" => "?0",
                    "sec-ch-ua-platform" => "\"Windows\"",
                    "user-agent" => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/133.0.0.0 Safari/537.36",
                    "sec-fetch-site" => "none",
                    "sec-fetch-mode" => "navigate",
                ],

            ];

            $response = $this->httpClient->request('GET', $url, $opts);
            //Digikey wants TLSv1.3, so try again with that if we get a 403
            if ($response->getStatusCode() === 403) {
                $opts['crypto_method'] = STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                $response = $this->httpClient->request('GET', $url, $opts);
            }
            # if you have these changes and downloads still fail, check if it's due to an unknown certificate. Curl by
            # default uses the systems ca store and that doesn't contain all the intermediate certificates needed to
            # verify the leafs

            if (200 !== $response->getStatusCode()) {
                throw new AttachmentDownloadException('Status code: '.$response->getStatusCode());
            }

            //Open a temporary file in the attachment folder
            $fs->mkdir($attachment_folder);
            $fileHandler = @fopen($tmp_path, 'wb');
            if ($fileHandler === false) {
                $fileHandler = null;
                throw new IOException(sprintf('Failed to open "%s" for writing.', $tmp_path), path: $tmp_path);
            }

            $bytesDownloaded = 0;
            $maxSize = $this->getMaximumUserConfiguredUploadSize(); //We use the maximum user configured size here, PHPs limits dont apply

            //Write the downloaded data to file
            foreach ($this->httpClient->stream($response) as $chunk) {
                $content = $chunk->getContent();
                $bytesDownloaded += strlen($content);

                //Ensure the size does not get too large to avoid filling up the disk easily.
                //If the file is too big, cancel the download and delete the temporary file.
                if ($bytesDownloaded > $maxSize) {
                    $response->cancel();
                    fclose($fileHandler);
                    unlink($tmp_path); //Delete the temporary file, because it is too big

                    throw new AttachmentDownloadException(
                        sprintf(
                            'The downloaded file is too big! Maximum size is %.1f MB!',
                            $maxSize / 1000 / 1000
                        ));
                }

                //Writing fails e.g. if the disk is full, then the file would be incomplete
                if (@fwrite($fileHandler, $content) !== strlen($content)) {
                    throw new IOException(sprintf('Failed to write to "%s".', $tmp_path), path: $tmp_path);
                }
            }
            fclose($fileHandler);
            $fileHandler = null;

            //File download should be finished here, so determine the new filename and extension
            $headers = $response->getHeaders();
            //Try to determine a filename from the content disposition header
            $filename = isset($headers['content-disposition'])
                ? $this->getFilenameFromContentDisposition($headers['content-disposition'][0]) : '';

            //If we don't know filename yet, try to determine it out of url
            if ('' === $filename) {
                $filename = self::getFilenameFromURL((string) $url);
            }

            //Set original file
            $attachment->setFilename(self::limitFilenameLength($filename));

            //Check if we have an extension given
            $pathinfo = pathinfo($filename);
            if (isset($pathinfo['extension']) && $pathinfo['extension'] !== '') {
                $new_ext = $pathinfo['extension'];
            } else { //Otherwise we have to guess the extension for the new file, based on its content
                $new_ext = $this->mimeTypes->getExtensions($this->mimeTypes->guessMimeType($tmp_path))[0] ?? 'tmp';
            }

            // Use a safe extension immediately so the file never lands on disk with a dangerous extension (TOCTOU prevention)
            $safeExt = $this->getSafeExtension($new_ext);

            //Rename the file to its new name and save path to attachment entity
            $new_path = $attachment_folder.DIRECTORY_SEPARATOR.$this->generateAttachmentFilename($attachment, $safeExt);
            $fs->rename($tmp_path, $new_path);

            //Make our file path relative to %BASE%
            $new_path = $this->pathResolver->realPathToPlaceholder($new_path);
            //Save the path to the attachment
            $attachment->setInternalPath($new_path);
        } catch (TransportExceptionInterface $exception) {
            $this->cleanUpFailedDownload($fileHandler, $tmp_path);
            throw new AttachmentDownloadException('Transport error: '.$exception->getMessage(), previous: $exception);
        } catch (IOExceptionInterface $exception) {
            //The file could not be stored (e.g. the folder is not writable or the disk is full)
            $this->cleanUpFailedDownload($fileHandler, $tmp_path);
            throw new AttachmentDownloadException('Storage error: '.$exception->getMessage(), previous: $exception);
        }

        return $attachment;
    }

    /**
     * Extracts the filename from a content disposition header, without any directory parts.
     * Returns an empty string, if the header contains no usable filename.
     */
    private function getFilenameFromContentDisposition(string $header): string
    {
        $parameters = array_change_key_case(HeaderUtils::combine(HeaderUtils::split($header, ';=')));

        //The extended parameter (RFC 6266) takes precedence, it has the form charset'language'percent-encoded-value
        $filename = '';
        if (is_string($parameters['filename*'] ?? null)
            && preg_match("/^(UTF-8|ISO-8859-1)'[^']*'(.*)$/is", $parameters['filename*'], $matches) === 1) {
            $filename = rawurldecode($matches[2]);
            if (strcasecmp($matches[1], 'ISO-8859-1') === 0) {
                $filename = mb_convert_encoding($filename, 'UTF-8', 'ISO-8859-1');
            }
        }
        if ($filename === '' && is_string($parameters['filename'] ?? null)) {
            $filename = $parameters['filename'];
        }

        return self::sanitizeFilename($filename);
    }

    /**
     * Determines the (decoded) filename from the path of the given URL.
     * Returns an empty string, if the URL contains no usable filename.
     */
    public static function getFilenameFromURL(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) ? self::sanitizeFilename(rawurldecode(basename($path))) : '';
    }

    /**
     * Removes everything from an external filename, which can not be part of a filename.
     */
    private static function sanitizeFilename(string $filename): string
    {
        //Some servers send non UTF-8 bytes, which could not be saved in the database
        if (!mb_check_encoding($filename, 'UTF-8')) {
            $filename = mb_convert_encoding($filename, 'UTF-8', 'ISO-8859-1');
        }

        //Remove directories (basename() is not used, as it depends on the locale) and control characters
        $filename = (string) preg_replace(['#^.*[/\\\\]#s', '#[\x00-\x1F\x7F]#'], '', $filename);

        return in_array($filename, ['.', '..'], true) ? '' : $filename;
    }

    /**
     * Shortens the filename to the length, which can be stored in the database. The extension is kept.
     */
    private static function limitFilenameLength(string $filename): string
    {
        if (mb_strlen($filename) <= self::MAX_ORIGINAL_FILENAME_LENGTH) {
            return $filename;
        }

        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $suffix = $extension !== '' && mb_strlen($extension) <= self::MAX_EXTENSION_LENGTH ? '.'.$extension : '';

        return mb_substr($filename, 0, self::MAX_ORIGINAL_FILENAME_LENGTH - mb_strlen($suffix)).$suffix;
    }

    /**
     * Closes the file handle and deletes the temporary file of a failed download, so no partial file is left behind.
     * @param resource|null $fileHandler
     */
    private function cleanUpFailedDownload(mixed $fileHandler, string $tmp_path): void
    {
        if (is_resource($fileHandler)) {
            fclose($fileHandler);
        }
        if (is_file($tmp_path)) {
            @unlink($tmp_path);
        }
    }

    /**
     * Moves the given uploaded file to a permanent place and saves it into the attachment.
     *
     * @param Attachment   $attachment The attachment in which the file should be saved
     * @param UploadedFile $file       The file which was uploaded
     * @param bool         $secureAttachment True if the file should be moved to the secure attachment storage
     *
     * @return Attachment The attachment with the new filepath
     */
    protected function upload(Attachment $attachment, UploadedFile $file, bool $secureAttachment): Attachment
    {
        // Use a safe extension immediately so the file never lands on disk with a dangerous extension (TOCTOU prevention)
        $safeExt = $this->getSafeExtension($file->getClientOriginalExtension());

        //Move our temporary attachment to its final location
        $file_path = $file->move(
            $this->generateAttachmentPath($attachment, $secureAttachment),
            $this->generateAttachmentFilename($attachment, $safeExt)
        )->getRealPath();

        //Make our file path relative to %BASE%
        $file_path = $this->pathResolver->realPathToPlaceholder($file_path);
        //Save the path to the attachment
        $attachment->setInternalPath($file_path);
        //reset any external paths the attachment might have had
        $attachment->setExternalPath(null);
        //And save original filename
        $attachment->setFilename(self::limitFilenameLength($file->getClientOriginalName()));

        return $attachment;
    }

    /**
     * Creates a temporary copy of the file a user uploaded to create a part from.
     * @throws AttachmentDownloadException If the file is not available (anymore)
     */
    private function createFileFromUploadedDocument(string $token, string $filename): UploadedFile
    {
        $path = $this->uploadedDocumentStorage->retrieveFilePath($token)
            ?? throw new AttachmentDownloadException('The uploaded file is not available anymore. Please upload it again.');

        //A copy, as the stored file must stay unchanged (the same upload can be used for another part)
        $tmpPath = tempnam(sys_get_temp_dir(), 'partdb_uploaded_document');
        if ($tmpPath === false) {
            throw new RuntimeException('Could not create a temporary file for the uploaded file!');
        }
        (new Filesystem())->copy($path, $tmpPath, true);

        //Test mode, as the file was not uploaded in this request (is_uploaded_file() would reject it). It is moved
        //away by upload(), so no temporary file is left over.
        return new UploadedFile($tmpPath, $filename, null, null, true);
    }

    /**
     * Parses the given file size string and returns the size in bytes.
     * Taken from https://github.com/symfony/symfony/blob/6.2/src/Symfony/Component/Validator/Constraints/File.php
     */
    private function parseFileSizeString(string $maxSize): int
    {
        $factors = [
            'k' => 1000,
            'ki' => 1 << 10,
            'm' => 1000 * 1000,
            'mi' => 1 << 20,
            'g' => 1000 * 1000 * 1000,
            'gi' => 1 << 30,
        ];
        if (ctype_digit($maxSize)) {
            return (int) $maxSize;
        }

        if (preg_match('/^(\d++)('.implode('|', array_keys($factors)).')$/i', $maxSize, $matches)) {
            return (((int) $matches[1]) * $factors[strtolower($matches[2])]);
        }

        throw new RuntimeException(sprintf('"%s" is not a valid maximum size.', $maxSize));
    }

    /**
     * Parses a size limit of the php.ini and returns it in bytes. PHP uses 0 (and negative values) for no limit.
     */
    private function parsePHPSizeLimit(string $limit): int
    {
        $bytes = ini_parse_quantity($limit);

        return $bytes > 0 ? $bytes : PHP_INT_MAX;
    }

    /*
     * Returns the maximum effective upload size in bytes.
     * This is the minimum value of Part-DB max_file_size, and php.ini's post_max_size and upload_max_filesize.
     */
    public function getMaximumEffectiveUploadSize(): int
    {
        if ($this->max_upload_size_bytes) {
            return $this->max_upload_size_bytes;
        }

        $this->max_upload_size_bytes = min(
            $this->parsePHPSizeLimit((string) ini_get('post_max_size')),
            $this->parsePHPSizeLimit((string) ini_get('upload_max_filesize')),
            $this->parseFileSizeString($this->settings->maxFileSize)
        );

        return $this->max_upload_size_bytes;
    }

    /**
     * Returns the maximum user configured upload size in bytes.
     * @return int
     */
   public function getMaximumUserConfiguredUploadSize(): int
    {
        return $this->parseFileSizeString($this->settings->maxFileSize);
    }

    /**
     * Sanitizes the given SVG file, if the attachment is an internal SVG file.
     * @param  Attachment  $attachment
     * @return Attachment
     */
    public function sanitizeSVGAttachment(Attachment $attachment): Attachment
    {
        //We can not do anything on builtins or external ressources
        if ($attachment->isBuiltIn() || !$attachment->hasInternal()) {
            return $attachment;
        }

        //Resolve the path to the file
        $path = $this->pathResolver->placeholderToRealPath($attachment->getInternalPath());

        //Check if the file exists (path can be null when the placeholder is invalid)
        if ($path === null || !file_exists($path)) {
            return $attachment;
        }

        $guessed_mime_type = $this->mimeTypes->guessMimeType($path);

        //Check if the file is an SVG
        if ($guessed_mime_type === "image/svg+xml" || $attachment->getExtension() === "svg") {
            $this->SVGSanitizer->sanitizeFile($path);
        }

        return $attachment;
    }
}
