<?php

declare(strict_types=1);

namespace App\Form;

use App\DTO\SettingsDto;
use App\Repository\Criteria;
use App\Service\SettingsManager;
use App\Utils\DownvotesMode;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class SettingsType extends AbstractType
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $dto = $this->settingsManager->getDto();
        $this->logger->debug('downvotes mode is: {mode}', ['mode' => $dto->MBIN_DOWNVOTES_MODE]);
        $builder
            ->add('KBIN_DOMAIN')
            ->add('KBIN_CONTACT_EMAIL', EmailType::class)
            ->add('KBIN_TITLE')
            ->add('KBIN_META_TITLE')
            ->add('KBIN_META_DESCRIPTION')
            ->add('KBIN_META_KEYWORDS')
            ->add('MBIN_DEFAULT_THEME', ChoiceType::class, [
                'choices' => Criteria::THEME_OPTIONS,
            ])
            ->add('KBIN_HEADER_LOGO', CheckboxType::class, ['required' => false])
            ->add('KBIN_REGISTRATIONS_ENABLED', CheckboxType::class, ['required' => false])
            ->add('MBIN_SSO_REGISTRATIONS_ENABLED', CheckboxType::class, ['required' => false])
            ->add('KBIN_CAPTCHA_ENABLED', CheckboxType::class, ['required' => false])
            ->add('KBIN_MERCURE_ENABLED', CheckboxType::class, ['required' => false])
            ->add('KBIN_ADMIN_ONLY_OAUTH_CLIENTS', CheckboxType::class, ['required' => false])
            ->add('MBIN_SSO_ONLY_MODE', CheckboxType::class, ['required' => false])
            ->add('MBIN_PRIVATE_INSTANCE', CheckboxType::class, ['required' => false])
            ->add('KBIN_FEDERATED_SEARCH_ONLY_LOGGEDIN', CheckboxType::class, ['required' => false])
            ->add('MBIN_SIDEBAR_SECTIONS_RANDOM_LOCAL_ONLY', CheckboxType::class, ['required' => false])
            ->add('MBIN_SIDEBAR_SECTIONS_USERS_LOCAL_ONLY', CheckboxType::class, ['required' => false])
            ->add('MBIN_FEED_ALLOW_ENTRY_COMMENTS', CheckboxType::class, ['required' => false])
            ->add('MBIN_FEED_ALLOW_POST_COMMENTS', CheckboxType::class, ['required' => false])
            ->add('MBIN_RESTRICT_MAGAZINE_CREATION', CheckboxType::class, ['required' => false])
            ->add('MBIN_SSO_SHOW_FIRST', CheckboxType::class, ['required' => false])
            ->add('MBIN_DOWNVOTES_MODE', ChoiceType::class, [
                'choices' => DownvotesMode::GetChoices(),
                'choice_attr' => [
                    $dto->MBIN_DOWNVOTES_MODE => ['checked' => true],
                ],
            ])
            ->add('MBIN_NEW_USERS_NEED_APPROVAL', CheckboxType::class, ['required' => false])
            ->add('MBIN_STOPFORUMSPAM_ENABLED', CheckboxType::class, ['required' => false])
            ->add('MBIN_STOPFORUMSPAM_AUTO_REJECT', CheckboxType::class, ['required' => false])
            ->add('MBIN_STOPFORUMSPAM_MIN_CONFIDENCE', NumberType::class, ['attr' => ['min' => 0, 'max' => 100], 'constraints' => [new \Symfony\Component\Validator\Constraints\NotBlank()]])
            ->add('MBIN_STOPFORUMSPAM_MIN_FREQUENCY', IntegerType::class, ['attr' => ['min' => 1], 'constraints' => [new \Symfony\Component\Validator\Constraints\NotBlank()]])
            ->add('MBIN_CUSTOM_CSS_ENABLED', CheckboxType::class, ['required' => false])
            ->add('submit', SubmitType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(
            [
                'data_class' => SettingsDto::class,
            ]
        );
    }
}
