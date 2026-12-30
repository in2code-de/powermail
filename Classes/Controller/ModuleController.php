<?php

declare(strict_types=1);

namespace In2code\Powermail\Controller;

use In2code\Powermail\Domain\Model\Answer;
use In2code\Powermail\Domain\Model\Mail;
use In2code\Powermail\Domain\Repository\FormRepository;
use In2code\Powermail\Domain\Repository\MailRepository;
use In2code\Powermail\Domain\Repository\PageRepository;
use In2code\Powermail\Domain\Service\Export\BatchedMailQueryResult;
use In2code\Powermail\Domain\Service\SlidingWindowPagination;
use In2code\Powermail\Exception\FileCannotBeCreatedException;
use In2code\Powermail\Exception\NoPageAccessException;
use In2code\Powermail\Utility\BackendUtility;
use In2code\Powermail\Utility\BasicFileUtility;
use In2code\Powermail\Utility\ConfigurationUtility;
use In2code\Powermail\Utility\MailUtility;
use In2code\Powermail\Utility\ReportingUtility;
use In2code\Powermail\Utility\StringUtility;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Html;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Http\ForwardResponse;
use TYPO3\CMS\Extbase\Mvc\Exception\NoSuchArgumentException;
use TYPO3\CMS\Extbase\Object\Exception as ExceptionExtbaseObject;
use TYPO3\CMS\Extbase\Pagination\QueryResultPaginator;
use TYPO3\CMS\Extbase\Persistence\Exception\InvalidQueryException;
use TYPO3\CMS\Extbase\Reflection\Exception\PropertyNotAccessibleException;

/**
 * Class ModuleController for backend modules
 */
class ModuleController extends AbstractController
{
    protected ?ModuleData $moduleData = null;

    protected ModuleTemplate $moduleTemplate;

    public function __construct(
        protected FormRepository $formRepository,
        protected MailRepository $mailRepository,
        protected ModuleTemplateFactory $moduleTemplateFactory,
        protected IconFactory $iconFactory,
        protected PageRenderer $pageRenderer,
    ) {
        $this->isPhpSpreadsheetInstalled = class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class);
    }

    protected function initializeAction(): void
    {
        $this->piVars = $this->request->getArguments();
        $this->id = (int)($this->request->getQueryParams()['id'] ?? $this->request->getParsedBody()['id'] ?? null);

        // Security: enforce page access on the resolved (int) id. The framework's BackendModuleValidator only
        // checks canonical integer ids (MathUtility::canBeInterpretedAsInteger()), so a non-canonical id such
        // as "09002" would otherwise bypass its check while still resolving to a foreign pid here.
        if ($this->id > 0 && !BackendUtility::isPageAccessGranted($this->id)) {
            throw new NoPageAccessException('You don\'t have access to this page', 1755000000);
        }

        $this->moduleData = $this->request->getAttribute('moduleData');
        $this->moduleTemplate = $this->moduleTemplateFactory->create($this->request);
        $this->moduleTemplate->setTitle('Powermail');
        $this->moduleTemplate->setFlashMessageQueue($this->getFlashMessageQueue());
        $this->moduleTemplate->makeDocHeaderModuleMenu(['id' => $this->id]);
    }

    /**
     * @noinspection PhpUnused
     */
    public function dispatchAction(string $forwardToAction = 'list'): ResponseInterface
    {
        return (new ForwardResponse($forwardToAction))
            ->withControllerName('Module')
            ->withExtensionName('Powermail');
    }

    /**
     * @throws InvalidQueryException
     * @throws RouteNotFoundException
     * @throws NoSuchArgumentException
     * @noinspection PhpUnused
     */
    public function listAction(): ResponseInterface
    {
        $formUids = $this->mailRepository->findGroupedFormUidsToGivenPageUid($this->id);
        $mails = $this->mailRepository->findAllInPid($this->id, $this->settings, $this->piVars);

        $parsedBody = $this->request->getParsedBody() ?? [];
        assert(is_array($parsedBody));
        $currentPage = (int)($parsedBody['currentPage'] ?? $this->request->getQueryParams()['currentPage'] ?? 1);
        $currentPage = $currentPage > 0 ? $currentPage : 1;

        $itemsPerPage = (int)($this->settings['perPage'] ?? 10);
        $paginator = GeneralUtility::makeInstance(QueryResultPaginator::class, $mails, $currentPage, $itemsPerPage);
        $pagination = GeneralUtility::makeInstance(SlidingWindowPagination::class, $paginator, $itemsPerPage);

        $firstFormUid = StringUtility::conditionalVariable($this->piVars['filter']['form'] ?? '', key($formUids));
        $beUser = BackendUtility::getBackendUserAuthentication();
        $this->moduleTemplate->assignMultiple([
            'mails' => $mails,
            'formUids' => $formUids,
            'firstForm' => $this->formRepository->findByUid((int)$firstFormUid),
            'piVars' => $this->piVars,
            'pid' => $this->id,
            'moduleUri' => BackendUtility::getRoute('ajax_record_process'),
            'pagination' => [
                'pagination' => $pagination,
                'paginator' => $paginator,
            ],
            'settings' => $this->settings,
            'perPage' => $itemsPerPage,
            'writeAccess' => $beUser->check('tables_modify', Answer::TABLE_NAME)
                && $beUser->check('tables_modify', Mail::TABLE_NAME),
            'activateXlsxExport' => $this->isPhpSpreadsheetInstalled,
        ]);

        $this->moduleTemplate->makeDocHeaderModuleMenu(['id' => $this->id]);
        return $this->moduleTemplate->renderResponse('Module/List');
    }

    /**
     * @throws InvalidQueryException
     * @noinspection PhpUnused
     */
    public function exportXlsAction(): ?ResponseInterface
    {
        if ($this->isPhpSpreadsheetInstalled) {
            $this->view->assignMultiple(
                [
                    'mails' => $this->mailRepository->findAllInPidBatched(
                        $this->id,
                        $this->settings,
                        $this->piVars,
                        $this->getExportBatchSize()
                    ),
                    'fieldUids' => GeneralUtility::trimExplode(
                        ',',
                        StringUtility::conditionalVariable($this->piVars['export']['fields'] ?? '', ''),
                        true
                    ),
                ]
            );

            $fileName = StringUtility::conditionalVariable($this->settings['export']['filenameXls'] ?? '', 'export.xlsx');
            $tmpFilename = GeneralUtility::tempnam('export_');

            $reader = new Html();
            $spreadsheet = $reader->loadFromString($this->view->render());

            $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
            $writer->save($tmpFilename);

            return $this->responseFactory->createResponse()
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withAddedHeader('Content-Transfer-Encoding', 'Binary')
                ->withAddedHeader('Content-Disposition', 'attachment; filename="' . $fileName . '"')
                ->withAddedHeader('Pragma', 'no-cache')
                ->withBody($this->streamFactory->createStreamFromFile($tmpFilename));
        }

        return null;
    }

    /**
     * @throws InvalidQueryException
     * @noinspection PhpUnused
     */
    public function exportCsvAction(): ResponseInterface
    {
        $this->view->assignMultiple(
            [
                'mails' => $this->mailRepository->findAllInPidBatched(
                    $this->id,
                    $this->settings,
                    $this->piVars,
                    $this->getExportBatchSize()
                ),
                'fieldUids' => GeneralUtility::trimExplode(
                    ',',
                    StringUtility::conditionalVariable($this->piVars['export']['fields'] ?? '', ''),
                    true
                ),
            ]
        );

        $fileName = StringUtility::conditionalVariable($this->settings['export']['filenameCsv'] ?? '', 'export.csv');
        return $this->htmlResponse()
            ->withHeader('Content-Type', 'text/x-csv')
            ->withAddedHeader('Content-Disposition', 'attachment; filename="' . $fileName . '"')
            ->withAddedHeader('Pragma', 'no-cache')
        ;
    }

    /**
     * Number of mails that are held in memory at once while an export is being rendered
     */
    protected function getExportBatchSize(): int
    {
        return (int)($this->settings['export']['batchSize'] ?? 0)
            ?: BatchedMailQueryResult::DEFAULT_BATCH_SIZE;
    }

    /**
     * @throws InvalidQueryException
     * @throws RouteNotFoundException
     * @noinspection PhpUnused
     */
    public function reportingFormBeAction(): ResponseInterface
    {
        $mails = $this->mailRepository->findAllInPid($this->id, $this->settings, $this->piVars);
        $firstMail = $this->mailRepository->findFirstInPid($this->id);
        $groupedAnswers = ReportingUtility::getGroupedAnswersFromMails($mails);

        $this->moduleTemplate->assignMultiple(
            [
                'groupedAnswers' => $groupedAnswers,
                'mails' => $mails,
                'firstMail' => $firstMail,
                'piVars' => $this->piVars,
                'pid' => $this->id,
                'moduleUri' => BackendUtility::getRoute('ajax_record_process'),
                'perPage' => ($this->settings['perPage'] ?? 10),
            ]
        );
        return $this->moduleTemplate->renderResponse('Module/ReportingFormBe');
    }

    /**
     * @throws InvalidQueryException
     * @throws RouteNotFoundException
     * @throws PropertyNotAccessibleException
     * @noinspection PhpUnused
     */
    public function reportingMarketingBeAction(): ResponseInterface
    {
        $mails = $this->mailRepository->findAllInPid($this->id, $this->settings, $this->piVars);
        $firstMail = $this->mailRepository->findFirstInPid($this->id);
        $groupedMarketing = ReportingUtility::getGroupedMarketingPropertiesFromMails($mails);

        $this->moduleTemplate->assignMultiple(
            [
                'groupedMarketingStuff' => $groupedMarketing,
                'mails' => $mails,
                'firstMail' => $firstMail,
                'piVars' => $this->piVars,
                'pid' => $this->id,
                'moduleUri' => BackendUtility::getRoute('ajax_record_process'),
                'perPage' => ($this->settings['perPage'] ?? 10),
            ]
        );
        return $this->moduleTemplate->renderResponse('Module/ReportingMarketingBe');
    }

    /**
     * @throws InvalidQueryException
     * @throws ExceptionExtbaseObject
     * @noinspection PhpUnused
     */
    public function overviewBeAction(): ResponseInterface
    {
        $forms = $this->formRepository->findAllInPidAndRootline($this->id);
        $this->moduleTemplate->assign('forms', $forms);
        $this->moduleTemplate->assign('pid', $this->id);
        $this->moduleTemplate->makeDocHeaderModuleMenu(['id' => $this->id]);
        return $this->moduleTemplate->renderResponse('Module/OverviewBe');
    }

    public function initializeCheckBeAction(): void
    {
        $this->checkAdminPermissions();
    }

    public function checkBeAction(): ResponseInterface
    {
        $this->moduleTemplate->assign('pid', $this->id);
        $this->moduleTemplate->assign('settings', $this->settings['setup'] ?? []);
        $this->sendTestEmail($this->piVars['email'] ?? null);
        return $this->moduleTemplate->renderResponse('Module/CheckBe');
    }

    protected function sendTestEmail(?string $email = null): void
    {
        if ($email !== null && GeneralUtility::validEmail($email)) {
            $body = 'New Test Email from User ' . BackendUtility::getPropertyFromBackendUser('username');
            $body .= ' (' . GeneralUtility::getIndpEnv('HTTP_HOST') . ')';
            $senderEmail = ConfigurationUtility::getDefaultMailFromAddress('powermail@domain.net');
            $this->moduleTemplate->assignMultiple(
                [
                    'issent' => MailUtility::sendPlainMail($email, $senderEmail, 'New Powermail Test Email', $body),
                    'email' => $email,
                ]
            );
        }
    }

    /**
     * @noinspection PhpUnused
     */
    public function initializeConverterBeAction(): void
    {
        $this->checkAdminPermissions();
    }

    /**
     * @noinspection PhpUnused
     */
    public function initializeFixUploadFolderAction(): void
    {
        $this->checkAdminPermissions();
    }

    /**
     * @throws FileCannotBeCreatedException
     * @noinspection PhpUnused
     */
    public function fixUploadFolderAction(): ResponseInterface
    {
        $uploadFolder = (string)($this->settings['uploadPath'] ?? 'uploads/tx_powermail/');
        $service = GeneralUtility::makeInstance(\In2code\Powermail\Domain\Service\UploadFolderService::class);
        if ($service->isFalCombinedIdentifier($uploadFolder)) {
            try {
                $service->getOrCreateFolder($uploadFolder);
            } catch (\TYPO3\CMS\Core\Resource\Exception\FolderDoesNotExistException $e) {
                throw new FileCannotBeCreatedException(
                    'Folder ' . $uploadFolder . ' could not be created: ' . $e->getMessage(),
                    1730000010
                );
            }
        } else {
            BasicFileUtility::createFolderIfNotExists(GeneralUtility::getFileAbsFileName($uploadFolder));
        }
        return new ForwardResponse('checkBe');
    }

    /**
     * @noinspection PhpUnused
     */
    public function initializeFixWrongLocalizedFormsAction(): void
    {
        $this->checkAdminPermissions();
    }

    /**
     * @noinspection PhpUnused
     */
    public function fixWrongLocalizedFormsAction(): ResponseInterface
    {
        $this->formRepository->fixWrongLocalizedForms();
        return new ForwardResponse('checkBe');
    }

    /**
     * @noinspection PhpUnused
     */
    public function initializeFixWrongLocalizedPagesAction(): void
    {
        $this->checkAdminPermissions();
    }

    /**
     * @noinspection PhpUnused
     */
    public function fixWrongLocalizedPagesAction(): ResponseInterface
    {
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class);
        $pageRepository->fixWrongLocalizedPages();
        return new ForwardResponse('checkBe');
    }

    /**
     * Check if admin is logged in
     *        If not, forward to tools overview
     */
    protected function checkAdminPermissions(): ?ResponseInterface
    {
        if (!BackendUtility::isBackendAdmin()) {
            return new ForwardResponse('toolsBe');
        }

        return null;
    }

    public function downloadFile(ServerRequestInterface $request): ?ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        if (array_key_exists('file', $queryParams) && array_key_exists('hmac', $queryParams)) {
            $file = (string)$queryParams['file'];
            $fileName = basename($file);
            $folder = dirname($file) . '/';
            $service = GeneralUtility::makeInstance(\In2code\Powermail\Domain\Service\UploadFolderService::class);
            $fileIdentifier = $service->getFileIdentifier($folder, $fileName);
            $absoluteFileName = $fileIdentifier !== '' && $this->isValidHmac($fileIdentifier, $queryParams['hmac'])
                ? $service->getAbsoluteLocalPath($folder, $fileName)
                : '';
            if ($absoluteFileName !== '' && is_file($absoluteFileName)) {
                (mime_content_type($absoluteFileName) === false) ? $mimeType = '' : $mimeType = mime_content_type($absoluteFileName);
                return $this->responseFactory->createResponse()
                    ->withHeader('Content-Type', $mimeType)
                    ->withAddedHeader('Content-Disposition', 'attachment; filename="' . $fileName . '"')
                    ->withBody($this->streamFactory->createStreamFromFile($absoluteFileName));
            }
        }

        return new ForwardResponse('list');
    }

    protected function isValidHmac(string $fileName, string $hmacFromQuery): bool
    {
        $hmacGenerated = BasicFileUtility::getHmacForFile($fileName);
        return hash_equals($hmacGenerated, $hmacFromQuery);
    }
}
