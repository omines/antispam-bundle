<?php

/*
 * Symfony Anti-Spam Bundle
 * (c) Omines Internetbureau B.V. - https://omines.nl/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Omines\AntiSpamBundle\EventSubscriber;

use Omines\AntiSpamBundle\AntiSpam;
use Omines\AntiSpamBundle\AntiSpamBundle;
use Omines\AntiSpamBundle\AntiSpamEvents;
use Omines\AntiSpamBundle\Event\FormProcessedEvent;
use Omines\AntiSpamBundle\Event\FormViolationEvent;
use Omines\AntiSpamBundle\Form\AntiSpamFormError;
use Omines\AntiSpamBundle\Form\AntiSpamFormResult;
use Omines\AntiSpamBundle\Form\Type\HoneypotType;
use Omines\AntiSpamBundle\Form\Type\SubmitTimerType;
use Omines\AntiSpamBundle\Profile;
use Omines\AntiSpamBundle\Utility\VpnDetectionClient;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\Event\PostSubmitEvent;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Autoconfigure(shared: false)]
class FormProfileSubscriber implements EventSubscriberInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    private Profile $profile;

    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly RequestStack $requestStack,
        private readonly TranslatorInterface $translator,
        private readonly VpnDetectionClient $vpnDetection,
    ) {
    }

    public function setProfile(Profile $profile): void
    {
        $this->profile = $profile;
    }

    /**
     * @return array<FormEvents::*, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            FormEvents::PRE_SET_DATA => 'onPreSetData',
            FormEvents::POST_SET_DATA => 'onPostSetData',
            FormEvents::POST_SUBMIT => 'onPostSubmit',
        ];
    }

    public function onPreSetData(FormEvent $event): void
    {
        /*
         * Symfony Forms does not expose modifying options after creation, so the only way
         * to reliably modify options based on outside factors is to recreate the child
         * from its parent with updated options. Hence why the code below is so complex
         * instead of just creating a TextType extension. This is thankfully completely
         * safe as the Forms recognize which elements were added in the event handler.
         */
        foreach ($event->getForm()->all() as $name => $child) {
            $config = $child->getConfig();
            $type = $config->getType();
            while (null !== $type) {
                if ($type->getInnerType() instanceof TextType) {
                    /** @var array{constraints: Constraint[], ...} $options */
                    $options = $config->getOptions();
                    $this->applyTextTypeProfile($options);
                    $event->getForm()->add($name, $config->getType()->getInnerType()::class, $options);
                    break;
                }
                $type = $type->getParent();
            }
        }
    }

    public function onPostSetData(FormEvent $event): void
    {
        $form = $event->getForm();

        // Add honeypot field as required
        if ($honeypot = $this->profile->getHoneypotConfig()) {
            $form->add(self::uniqueFieldName($form, $honeypot['field']), HoneypotType::class, [
                'attr' => $honeypot['attributes'],
            ]);
        }

        // Add hidden and signed timer field
        if ($timer = $this->profile->getTimerConfig()) {
            if ($form->isRoot()) {
                $form->add(self::uniqueFieldName($form, $timer['field']), SubmitTimerType::class, [
                    'min' => $timer['min'],
                    'max' => $timer['max'],
                ]);
            } else {
                $this->logger?->info(sprintf('Ignoring timer configuration from profile "%s" on embedded form', $this->profile->getName()));
            }
        }
    }

    /**
     * Dispatch aggegrated events and merge all AntiSpamFormError instances into one if we are running a stealthy
     * operation in this form profile.
     */
    public function onPostSubmit(PostSubmitEvent $event): void
    {
        $form = $event->getForm();
        $request = $this->requestStack->getMainRequest();

        $this->checkIpAddress($form, $request?->getClientIp());

        $result = new AntiSpamFormResult($form, $this->profile);
        $this->eventDispatcher->dispatch(new FormProcessedEvent($result), AntiSpamEvents::FORM_PROCESSED);
        AntiSpam::setLastResult($result);

        if ($result->hasAntiSpamErrors()) {
            $this->logger?->info(sprintf('Form submission from IP %s at %s violated anti-spam rules', $request?->getClientIp() ?? 'unknown', $request?->getRequestUri() ?? 'unknown'));

            if ($this->eventDispatcher->dispatch(new FormViolationEvent($result), AntiSpamEvents::FORM_VIOLATION)->isCancelled()) {
                $result->clearAntiSpamErrors();
            } elseif ($this->profile->getStealth()) {
                $result->clearAntiSpamErrors();

                // Add a single error to replace all the aggregated ones
                $message = $this->translator->trans('form.stealthed', domain: AntiSpamBundle::TRANSLATION_DOMAIN);
                $form->addError(new AntiSpamFormError($message, 'form.stealthed'));
            }
        }
    }

    /**
     * This is the only check that leaves the server, so it runs last, and only for a form that passed all others.
     *
     * @template T
     *
     * @param FormInterface<T> $form
     */
    private function checkIpAddress(FormInterface $form, ?string $ip): void
    {
        $config = $this->profile->getVpnDetectionConfig();
        if (null === $config || null === $ip || !$form->isRoot() || count($form->getErrors(true)) > 0) {
            return;
        }

        $found = array_intersect($this->vpnDetection->lookup($ip, $config['api_key'], $config['timeout']), $config['reject']);
        if ([] !== $found) {
            $template = 'form.vpndetection.rejected';
            $message = $this->translator->trans($template, domain: AntiSpamBundle::TRANSLATION_DOMAIN);
            $form->addError(new AntiSpamFormError($message, $template, cause: sprintf('The IP address %s is listed as: %s', $ip, implode(', ', $found))));
        }
    }

    /**
     * @param array{constraints: array<Constraint>} $options
     */
    protected function applyTextTypeProfile(array &$options): void
    {
        if (!empty($constraints = $this->profile->getTextTypeConstraints())) {
            $options['constraints'][] = new Sequentially($constraints);
        }
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function uniqueFieldName(FormInterface $form, string $basename): string
    {
        $field = $basename;
        $counter = 0;
        while ($form->has($field)) {
            $field = $basename . ++$counter;
        }

        return $field;
    }
}
