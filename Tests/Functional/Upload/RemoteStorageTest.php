<?php

declare(strict_types=1);

namespace In2code\Powermail\Tests\Functional\Upload;

use In2code\Powermail\Controller\ModuleController;
use In2code\Powermail\Domain\Model\File;
use In2code\Powermail\Domain\Service\Mail\SendMailService;
use In2code\Powermail\Domain\Service\UploadService;
use In2code\Powermail\Tests\Functional\Fixtures\RemoteDriver;
use In2code\Powermail\ViewHelpers\Misc\GetHmacForFileViewHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Mail\MailMessage;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Class RemoteStorageTest
 *
 * Download and mail attachment of uploads. A remote FAL storage hands out a new temporary file with a
 * random name every time a local path is requested.
 */
final class RemoteStorageTest extends FunctionalTestCase
{
    private const FILE_CONTENT = 'content of the resume';

    protected array $testExtensionsToLoad = [
        'in2code/powermail',
    ];

    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'fal' => [
                'registeredDrivers' => [
                    'RemoteTest' => [
                        'class' => RemoteDriver::class,
                        'shortName' => 'RemoteTest',
                        'label' => 'Remote storage for tests',
                        'flexFormDS' => 'FILE:EXT:core/Configuration/Resource/Driver/LocalDriverFlexForm.xml',
                    ],
                ],
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createStorage(2, 'Local', 'local_storage');
        $this->createStorage(3, 'RemoteTest', 'remote_storage');
        $this->createFile('fileadmin/tx_powermail');
    }

    public static function uploadFolderDataProvider(): \Iterator
    {
        yield 'relative path' => ['fileadmin/tx_powermail/'];
        yield 'local FAL storage' => ['2:/tx_powermail/'];
        yield 'remote FAL storage' => ['3:/tx_powermail/'];
    }

    #[DataProvider('uploadFolderDataProvider')]
    #[Test]
    public function uploadedFileCanBeDownloadedInBackendModule(string $folder): void
    {
        $response = $this->download($folder . 'resume.pdf', $this->getHmac($folder, 'resume.pdf'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::FILE_CONTENT, (string)$response->getBody());
        self::assertSame('attachment; filename="resume.pdf"', $response->getHeaderLine('Content-Disposition'));
    }

    #[DataProvider('uploadFolderDataProvider')]
    #[Test]
    public function downloadIsRefusedWithHmacOfAnotherFile(string $folder): void
    {
        $response = $this->download($folder . 'resume.pdf', $this->getHmac($folder, 'other.pdf'));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
    }

    #[DataProvider('uploadFolderDataProvider')]
    #[Test]
    public function downloadOfMissingFileIsRefused(string $folder): void
    {
        $response = $this->download($folder . 'missing.pdf', $this->getHmac($folder, 'missing.pdf'));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
    }

    #[DataProvider('uploadFolderDataProvider')]
    #[Test]
    public function attachmentIsNamedLikeTheUploadedFile(string $folder): void
    {
        $file = new File('upload', 'resume.pdf', '');
        $file->setNewName('resume.pdf')->setUploadFolder($folder)->setUploaded(true);
        $uploadService = $this->createMock(UploadService::class);
        $uploadService->method('getFiles')->willReturn([$file]);
        GeneralUtility::setSingletonInstance(UploadService::class, $uploadService);

        $sendMailService = $this->getAccessibleMock(SendMailService::class, null, [], '', false);
        $sendMailService->_set('type', 'receiver');
        $sendMailService->_set('settings', [
            'receiver' => ['attachment' => '1'],
            'misc' => ['file' => ['folder' => $folder]],
        ]);
        $message = $sendMailService->_call('addAttachmentsFromUploads', new MailMessage());

        self::assertCount(1, $message->getAttachments());
        self::assertSame('resume.pdf', $message->getAttachments()[0]->getFilename());
        self::assertSame(self::FILE_CONTENT, $message->getAttachments()[0]->getBody());
    }

    private function getHmac(string $folder, string $fileName): string
    {
        $viewHelper = new GetHmacForFileViewHelper();
        $viewHelper->setArguments(['path' => $folder, 'fileName' => $fileName]);
        return $viewHelper->render();
    }

    private function download(string $file, string $hmac): ResponseInterface
    {
        $request = (new ServerRequest('https://typo3-testing.local/typo3/', 'GET'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withQueryParams(['file' => $file, 'hmac' => $hmac]);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $this->get(ModuleController::class)->downloadFile($request);
    }

    private function createStorage(int $uid, string $driver, string $directory): void
    {
        $this->createFile($directory . '/tx_powermail');
        $this->getConnectionPool()->getConnectionForTable('sys_file_storage')->insert('sys_file_storage', [
            'uid' => $uid,
            'name' => $driver,
            'driver' => $driver,
            'is_browsable' => 1,
            'is_writable' => 1,
            'is_online' => 1,
            'configuration' => '<?xml version="1.0" encoding="utf-8" standalone="yes" ?><T3FlexForms><data>'
                . '<sheet index="sDEF"><language index="lDEF">'
                . '<field index="basePath"><value index="vDEF">' . $directory . '/</value></field>'
                . '<field index="pathType"><value index="vDEF">relative</value></field>'
                . '</language></sheet></data></T3FlexForms>',
        ]);
    }

    private function createFile(string $directory): void
    {
        $path = Environment::getPublicPath() . '/' . $directory;
        GeneralUtility::mkdir_deep($path);
        file_put_contents($path . '/resume.pdf', self::FILE_CONTENT);
        file_put_contents($path . '/other.pdf', 'content of another file');
    }
}
