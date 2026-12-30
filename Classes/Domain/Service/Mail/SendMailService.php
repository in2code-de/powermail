<?php

declare(strict_types=1);
namespace In2code\Powermail\Domain\Service\Mail;

use Exception;
use In2code\Powermail\Domain\Model\Mail;
use In2code\Powermail\Domain\Repository\MailRepository;
use In2code\Powermail\Domain\Service\UploadService;
use In2code\Powermail\Events\SendMailServiceCreateEmailBodyEvent;
use In2code\Powermail\Events\SendMailServicePrepareAndSendEvent;
use In2code\Powermail\Utility\ArrayUtility;
use In2code\Powermail\Utility\ObjectUtility;
use In2code\Powermail\Utility\SessionUtility;
use In2code\Powermail\Utility\TemplateUtility;
use In2code\Powermail\Utility\TypoScriptUtility;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Mail\MailMessage;
use TYPO3\CMS\Core\TypoScript\TypoScriptService;
use TYPO3\CMS\Core\Utility\ArrayUtility as ArrayUtilityCore;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Configuration\Exception\InvalidConfigurationTypeException;
use TYPO3\CMS\Extbase\Mvc\Request;

/**
 * Class SendMailService
 */
class SendMailService
{
    /**
     * Keys of the $email array that can hold a Fluid template at all
     */
    private const PARSABLE_KEYS = [
        'receiverName',
        'receiverEmail',
        'senderName',
        'senderEmail',
        'replyToName',
        'replyToEmail',
        'subject',
    ];

    /**
     * Per mail type those keys of the $email array that were written by an editor (FlexForm) or an
     * integrator (TypoScript) and may therefore contain Fluid. That is a documented feature - a
     * subject "Message from {firstname}" or a receiver "{f:cObject(typoscriptObjectPath:'lib.x')}".
     *
     * Every key that is not listed for a type holds a value that a website visitor can submit: the
     * sender of a mail to the receiver is the visitor, and the receiver of a mail to the sender is
     * the visitor as well. Such a value must never be used as a Fluid template source, because that
     * would let a visitor execute ViewHelpers.
     *
     * receiverEmail is listed for no type: for receiver and disclaimer mails it was already parsed in
     * ReceiverMailReceiverPropertiesService::getEmailsFromFlexForm() - with the visitor values
     * substituted into it - and it always holds a validated email address afterwards. Note that
     * GeneralUtility::validEmail() accepts a quoted local part, so an address is no proof that a
     * value is harmless.
     */
    private const CONFIGURED_KEYS_PER_TYPE = [
        'receiver' => ['receiverName', 'subject'],
        'disclaimer' => ['receiverName', 'subject'],
        'sender' => ['senderName', 'senderEmail', 'replyToName', 'replyToEmail', 'subject'],
        'optin' => ['senderName', 'senderEmail', 'replyToName', 'replyToEmail', 'subject'],
    ];

    /**
     * Mail types of other extensions have an unknown provenance, so only the subject is treated as a
     * configured value. Override getKeysAllowedToContainFluid() to widen this for an own mail type.
     */
    private const CONFIGURED_KEYS_FALLBACK = ['subject'];

    protected array $settings;

    protected array $configuration;

    protected ?array $overwriteConfig = null;

    protected Mail $mail;

    protected string $type = 'receiver';

    private readonly EventDispatcherInterface $eventDispatcher;

    /**
     * Constructor
     */
    public function __construct(private readonly Request $request)
    {
        $this->eventDispatcher = GeneralUtility::makeInstance(EventDispatcherInterface::class);
    }

    /**
     * This is the main-function for sending Mails
     *
     * @param array $email Array with all needed mail information
     *        $email['receiverName'] = 'Name';
     *        $email['receiverEmail'] = 'receiver@mail.com';
     *        $email['senderName'] = 'Name';
     *        $email['senderEmail'] = 'sender@mail.com';
     *        $email['replyToName'] = 'Name';
     *        $email['replyToEmail'] = 'sender@mail.com';
     *        $email['subject'] = 'Subject line';
     *        $email['template'] = 'PathToTemplate/';
     *        $email['rteBody'] = 'This is the <b>content</b> of the RTE';
     *        $email['format'] = 'both'; // or plain or html
     * @param array $settings TypoScript Settings
     * @param string $type Email to "sender" or "receiver"
     * @return bool Mail successfully sent
     * @throws InvalidConfigurationTypeException
     * @throws Exception
     */
    public function sendMail(array $email, Mail $mail, array $settings, string $type = 'receiver'): bool
    {
        $this->initialize($mail, $settings, $type);
        $this->parseAndOverwriteVariables($email, $mail);

        if (GeneralUtility::validEmail($email['receiverEmail']) === false ||
            GeneralUtility::validEmail($email['senderEmail']) === false) {
            return false;
        }

        if (empty($email['subject'])) {
            // don't want an error flashmessage
            return true;
        }

        return $this->prepareAndSend($email);
    }

    /**
     * @throws InvalidConfigurationTypeException
     * @throws Exception
     */
    protected function prepareAndSend(array $email): bool
    {
        $message = GeneralUtility::makeInstance(MailMessage::class);
        $message
            ->setTo([$email['receiverEmail'] => $email['receiverName']])
            ->setFrom([$email['senderEmail'] => $email['senderName']])
            ->setReplyTo([$email['replyToEmail'] => $email['replyToName']])
            ->setSubject($email['subject']);
        $message = $this->addCc($message);
        $message = $this->addBcc($message);
        $message = $this->addReturnPath($message);
        $message = $this->addReplyAddresses($message);
        $message = $this->addPriority($message);
        $message = $this->addAttachmentsFromUploads($message);
        $message = $this->addAttachmentsFromTypoScript($message);
        $message = $this->addHtmlBody($message, $email);
        $message = $this->addPlainBody($message, $email);
        $message = $this->addSenderHeader($message);

        $email['send'] = true;
        /** @var SendMailServicePrepareAndSendEvent $event */
        $event = $this->eventDispatcher->dispatch(
            new SendMailServicePrepareAndSendEvent($message, $email, $this)
        );
        $email = $event->getEmail();
        $message = $event->getMailMessage();
        if ($event->isAllowedToSend() === false) {
            if ($GLOBALS['TYPO3_CONF_VARS']['BE']['debug']) {
                $logger = ObjectUtility::getLogger(self::class);
                $logger->info('Mail was not sent: Event set to abort sending. Email array after event:', [$email]);
            }

            return false;
        }

        $message->send();
        $this->updateMail($email);
        return $message->isSent();
    }

    /**
     * Add CC receivers
     */
    protected function addCc(MailMessage $message): MailMessage
    {
        $ccValue = ObjectUtility::getContentObject()->cObjGetSingle(
            $this->overwriteConfig['cc'] ?? '',
            $this->overwriteConfig['cc.'] ?? []
        );
        if (!empty($ccValue)) {
            $message->setCc(GeneralUtility::trimExplode(',', $ccValue, true));
        }

        return $message;
    }

    /**
     * Add BCC receivers
     */
    protected function addBcc(MailMessage $message): MailMessage
    {
        $bccValue = ObjectUtility::getContentObject()->cObjGetSingle(
            $this->overwriteConfig['bcc'] ?? '',
            $this->overwriteConfig['bcc.'] ?? []
        );
        if (!empty($bccValue)) {
            $message->setBcc(GeneralUtility::trimExplode(',', $bccValue, true));
        }

        return $message;
    }

    /**
     * Add return path
     */
    protected function addReturnPath(MailMessage $message): MailMessage
    {
        $returnPathValue = ObjectUtility::getContentObject()->cObjGetSingle(
            $this->overwriteConfig['returnPath'] ?? '',
            $this->overwriteConfig['returnPath.'] ?? []
        );
        if (!empty($returnPathValue)) {
            $message->setReturnPath($returnPathValue);
        }

        return $message;
    }

    /**
     * Add reply addresses if replyToEmail and replyToName isset
     */
    protected function addReplyAddresses(MailMessage $message): MailMessage
    {
        $replyToEmail = ObjectUtility::getContentObject()->cObjGetSingle(
            $this->overwriteConfig['replyToEmail']??'',
            $this->overwriteConfig['replyToEmail.']??[]
        );
        $replyToName = ObjectUtility::getContentObject()->cObjGetSingle(
            $this->overwriteConfig['replyToName']??'',
            $this->overwriteConfig['replyToName.']??[]
        );
        if (!empty($replyToEmail) && !empty($replyToName)) {
            $message->setReplyTo([$replyToEmail => $replyToName]);
        }

        return $message;
    }

    /**
     * Add mail priority
     */
    protected function addPriority(MailMessage $message): MailMessage
    {
        $message->priority(1);
        if ($this->type === 'sender') {
            $this->settings['sender']['overwrite'] ??= [];
            $message->priority((int)($this->settings['sender']['overwrite']['priority']??0));
        } elseif ($this->type === 'receiver') {
            $this->settings['receiver']['overwrite'] ??= [];
            $message->priority((int)($this->settings['receiver']['overwrite']['priority']??0));
        }

        return $message;
    }

    /**
     * @throws Exception
     */
    protected function addAttachmentsFromUploads(MailMessage $message): MailMessage
    {
        if (!empty($this->settings[$this->type]['attachment']) && !empty($this->settings['misc']['file']['folder'])) {
            /** @var UploadService $uploadService */
            $uploadService = GeneralUtility::makeInstance(UploadService::class);
            foreach ($uploadService->getFiles() as $file) {
                if ($file->isUploaded() && $file->isValid() && $file->isFileExisting()) {
                    $message->attachFromPath($file->getNewPathAndFilename(true), $file->getNewName());
                }
            }
        }

        return $message;
    }

    /**
     * Add attachments from TypoScript definition
     */
    protected function addAttachmentsFromTypoScript(MailMessage $message): MailMessage
    {
        $filesValue = ObjectUtility::getContentObject()->cObjGetSingle(
            $this->configuration[$this->type . '.']['addAttachment']??'',
            $this->configuration[$this->type . '.']['addAttachment.']??[]
        );
        if (!empty($filesValue)) {
            $files = GeneralUtility::trimExplode(',', $filesValue, true);
            foreach ($files as $file) {
                $fileAbsolute = GeneralUtility::getFileAbsFileName($file);
                if (file_exists($fileAbsolute)) {
                    $message->attachFromPath($fileAbsolute);
                } else {
                    $logger = ObjectUtility::getLogger(self::class);
                    $logger->critical('File to attach does not exist', [$file]);
                }
            }
        }

        return $message;
    }

    /**
     * @throws InvalidConfigurationTypeException
     * @throws Exception
     */
    protected function addHtmlBody(MailMessage $message, array $email): MailMessage
    {
        if ($email['format'] !== 'plain') {
            $message->html($this->createEmailBody($email));
        }

        return $message;
    }

    /**
     * @throws InvalidConfigurationTypeException
     * @throws Exception
     */
    protected function addPlainBody(MailMessage $message, array $email): MailMessage
    {
        if ($email['format'] !== 'html') {
            $plaintextService = GeneralUtility::makeInstance(PlaintextService::class);
            $message->text($plaintextService->makePlain($this->createEmailBody($email)));
        }

        return $message;
    }

    /**
     * Set Sender Header according to RFC 2822 - 3.6.2 Originator fields
     */
    protected function addSenderHeader(MailMessage $message): MailMessage
    {
        if ($this->type === 'sender') {
            $senderHeaderConfig= $this->configuration['sender.']['senderHeader.'] ?? [];
        } elseif ($this->type === 'receiver') {
            $senderHeaderConfig = $this->configuration['receiver.']['senderHeader.'] ?? [];
        } elseif ($this->type === 'optin') {
            $senderHeaderConfig = $this->configuration['optin.']['senderHeader.'] ?? [];
        } elseif ($this->type === 'disclaimer') {
            $senderHeaderConfig = $this->configuration['disclaimer.']['senderHeader.'] ?? [];
        }

        $email = ObjectUtility::getContentObject()->cObjGetSingle(
            $senderHeaderConfig['email']??'',
            $senderHeaderConfig['email.']??[]
        );
        $name = ObjectUtility::getContentObject()->cObjGetSingle(
            $senderHeaderConfig['name']??'',
            $senderHeaderConfig['name.']??[]
        );
        if (GeneralUtility::validEmail($email)) {
            if (empty($name)) {
                $name = null;
            }

            $message->setSender($email, $name);
        }

        return $message;
    }

    /**
     * @throws InvalidConfigurationTypeException
     * @throws Exception
     */
    protected function createEmailBody(array $email): string
    {
        $standaloneView = TemplateUtility::getDefaultStandAloneView();
        $standaloneView->setRequest($this->request);
        $standaloneView->setTemplatePathAndFilename(TemplateUtility::getTemplatePath($email['template'] . '.html'));

        // variables
        $mailRepository = GeneralUtility::makeInstance(MailRepository::class);
        $variablesWithMarkers = $mailRepository->getVariablesWithMarkersFromMail($this->mail);
        $standaloneView->assignMultiple($variablesWithMarkers);
        $standaloneView->assignMultiple($mailRepository->getLabelsWithMarkersFromMail($this->mail));
        $standaloneView->assignMultiple(
            [
                'variablesWithMarkers' => ArrayUtility::htmlspecialcharsOnArray($variablesWithMarkers),
                'powermail_all' => TemplateUtility::powermailAll($this->mail, 'mail', $this->settings, $this->type),
                'powermail_rte' => $email['rteBody'],
                'marketingInfos' => SessionUtility::getMarketingInfos(),
                'mail' => $this->mail,
                'email' => $email,
                'settings' => $this->settings,
            ]
        );
        if (!empty($email['variables'])) {
            $standaloneView->assignMultiple($email['variables']);
        }

        /** @var SendMailServiceCreateEmailBodyEvent $event */
        $event = $this->eventDispatcher->dispatch(
            new SendMailServiceCreateEmailBodyEvent($standaloneView, $email, $this, $this->request)
        );
        $body = $event->getStandaloneView()->render();
        $this->mail->setBody($body);
        return $body;
    }

    /**
     * Update mail record with parsed fields
     */
    protected function updateMail(array $email): void
    {
        if ($this->type === 'receiver' && $email['variables']['hash'] === '') {
            $this->mail->setSenderMail($email['senderEmail']);
            $this->mail->setSenderName($email['senderName']);
            $this->mail->setReceiverMail($email['receiverEmail']);
            $this->mail->setSubject($email['subject']);
        }
    }

    protected function getConfigurationFromSettings(array $settings): array
    {
        $typoScriptService = GeneralUtility::makeInstance(TypoScriptService::class);
        return $typoScriptService->convertPlainArrayToTypoScriptArray($settings);
    }

    /**
     * Parsing variables with fluid engine to allow viewhelpers in flexform
     *
     * Only values that were written in FlexForm or TypoScript are parsed - never a value that was
     * submitted by a website visitor, see getKeysAllowedToContainFluid().
     *
     * @throws Exception
     */
    protected function parseAndOverwriteVariables(array &$email, Mail $mail): void
    {
        $mailRepository = GeneralUtility::makeInstance(MailRepository::class);
        $email['subject'] = TypoScriptUtility::overwriteValueFromTypoScript(
            $email['subject'],
            $this->overwriteConfig,
            'subject'
        );
        $email['senderName'] = TypoScriptUtility::overwriteValueFromTypoScript(
            $email['senderName'],
            $this->overwriteConfig,
            'senderName'
        );
        $email['senderEmail'] = TypoScriptUtility::overwriteValueFromTypoScript(
            $email['senderEmail'],
            $this->overwriteConfig,
            'senderEmail'
        );
        $email['replyToName'] = TypoScriptUtility::overwriteValueFromTypoScript(
            $email['replyToName'],
            $this->overwriteConfig,
            'replyToName'
        );
        $email['replyToEmail'] = TypoScriptUtility::overwriteValueFromTypoScript(
            $email['replyToEmail'],
            $this->overwriteConfig,
            'replyToEmail'
        );
        $email['receiverName'] = TypoScriptUtility::overwriteValueFromTypoScript(
            $email['receiverName'],
            $this->overwriteConfig,
            'name'
        );
        if ($this->type !== 'receiver') {
            // overwrite with TypoScript already done in ReceiverMailReceiverPropertiesService
            $email['receiverEmail'] = TypoScriptUtility::overwriteValueFromTypoScript(
                $email['receiverEmail'],
                $this->overwriteConfig,
                'email'
            );
        }

        foreach ($this->getKeysAllowedToContainFluid() as $key) {
            $email[$key] = $this->parseWithFluid(
                $email[$key],
                $mailRepository->getVariablesWithMarkersFromMail($mail)
            );
        }
    }

    /**
     * Security: only values that were written by an editor or an integrator may be used as a Fluid
     * template source
     *
     * @see self::CONFIGURED_KEYS_PER_TYPE
     * @return string[]
     */
    protected function getKeysAllowedToContainFluid(): array
    {
        $configuredKeys = self::CONFIGURED_KEYS_PER_TYPE[$this->type] ?? self::CONFIGURED_KEYS_FALLBACK;

        // iterate the full list instead of the allowlist to keep the original parsing order
        return array_values(
            array_filter(
                self::PARSABLE_KEYS,
                static fn (string $key): bool => in_array($key, $configuredKeys, true)
            )
        );
    }

    /**
     * @param array<string, mixed> $variables
     */
    protected function parseWithFluid(string $value, array $variables): string
    {
        return TemplateUtility::fluidParseString($value, $variables);
    }

    /**
     * @throws Exception
     */
    protected function initialize(Mail $mail, array $settings, string $type): void
    {
        $this->mail = $mail;
        $this->settings = $settings;
        $this->configuration = $this->getConfigurationFromSettings($settings);
        if (ArrayUtilityCore::isValidPath($this->configuration, $type . './overwrite.')) {
            $this->overwriteConfig = $this->configuration[$type . '.']['overwrite.'];
        }

        $mailRepository = GeneralUtility::makeInstance(MailRepository::class);
        ObjectUtility::getContentObject()->start($mailRepository->getVariablesWithMarkersFromMail($mail));
        $this->type = $type;
    }

    public function getMail(): Mail
    {
        return $this->mail;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getSettings(): array
    {
        return $this->settings;
    }

    public function getConfiguration(): array
    {
        return $this->configuration;
    }

    public function getOverwriteConfig(): array
    {
        return $this->overwriteConfig;
    }
}
