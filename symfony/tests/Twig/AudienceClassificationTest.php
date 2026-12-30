<?php

namespace App\Tests\Twig;

use App\Model\Classification;
use App\Twig\Extension\AppExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class AudienceClassificationTest extends TestCase
{
    private function render(Classification $classification, string $locale = 'en') : string
    {
        $root = dirname(__DIR__, 2);
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', $root.'/translations/messages.'.$locale.'.yml', $locale);

        $twig = new Environment(new FilesystemLoader($root.'/templates'));
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addExtension(new AppExtension(new RequestStack()));

        return $twig->render('audience/classification.html.twig', ['classification' => $classification]);
    }

    public function testEmptyAudienceExplainsWhySendingIsDisabled() : void
    {
        $empty = new Classification();
        $html = $this->render($empty);
        $this->assertStringContainsString("prop('disabled', 'disabled')", $html);
        $this->assertStringContainsString('Select at least one recipient.', $html);
        $this->assertStringContainsString('Sélectionnez au moins un destinataire.', $this->render($empty, 'fr'));
    }

    public function testDisabledRecipientKeepsProblemDetails() : void
    {
        $classification = new Classification();
        $classification->setDisabled([1]);
        $html = $this->render($classification);
        $this->assertStringContainsString('id="open-problems"', $html);
        $this->assertStringContainsString('Select at least one recipient.', $html);
    }

    public function testEnabledButtonHasNoEmptyAudienceHint() : void
    {
        $classification = new Classification();
        $classification->setReachable([1]);
        $html = $this->render($classification);
        $this->assertStringContainsString("prop('disabled', false)", $html);
        $this->assertStringNotContainsString('Select at least one recipient.', $html);
    }
}
