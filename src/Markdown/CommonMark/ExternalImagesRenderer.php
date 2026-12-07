<?php

declare(strict_types=1);

namespace App\Markdown\CommonMark;

use App\Markdown\MarkdownConverter;
use App\Markdown\RenderTarget;
use App\Utils\UrlUtils;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\NodeIterator;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;

final class ExternalImagesRenderer implements NodeRendererInterface, ConfigurationAwareInterface
{
    private ConfigurationInterface $config;

    #[\Override]
    public function setConfiguration(ConfigurationInterface $configuration): void
    {
        $this->config = $configuration;
    }

    /**
     * @param Image $node
     */
    #[\Override]
    public function render(
        Node $node,
        ChildNodeRendererInterface $childRenderer,
    ): HtmlElement {
        /** @var Image $node */
        Image::assertInstanceOf($node);

        $renderTarget = $this->config->get('kbin')[MarkdownConverter::RENDER_TARGET];

        $url = $node->getUrl();
        $label = null;

        if (!UrlUtils::checkValidUrl($url, true)) {
            return EmbedElement::buildDestructed(htmlspecialchars($url), htmlspecialchars($this->getAltText($node)));
        }

        if (RenderTarget::Page === $renderTarget) {
            // self destructs rendering if parent is a link
            // because while commonmark permits putting image inside link label,
            // html does not allow nested interactive contents inside <a>
            // see: https://spec.commonmark.org/0.30/#example-516
            // and: https://developer.mozilla.org/en-US/docs/Web/HTML/Element/a#technical_summary
            if ($node->parent() && $node->parent() instanceof Link) {
                return EmbedElement::buildDestructed(htmlspecialchars($url), htmlspecialchars($this->getAltText($node)));
            }

            // skip rendering links inside the label (not allowed) and skip potentially harmful elements
            if ($node->hasChildren()) {
                $cnodes = [];
                foreach ($node->children() as $n) {
                    // try searching for the first StringContainerInterface child as only such can be converted to a literal
                    if (!$n instanceof StringContainerInterface) {
                        $c = $n->firstChild();
                        for ($depth = 0; $depth < 4; ++$depth) {
                            if (null === $c || $c instanceof StringContainerInterface) {
                                break;
                            }
                            $c = $c->firstChild();
                        }
                        if (null !== $c) {
                            $n = $c;
                        }
                    }

                    if ($n instanceof StringContainerInterface) {
                        if (!EmbedElement::checkForbiddenDescendantNodes($n, true)) {
                            $cnodes[] = new Text($n->getLiteral());
                        } else {
                            $cnodes[] = $n;
                        }
                    } else {
                        $cnodes[] = new Text('_'.new \ReflectionClass($n)->getShortName().'_');
                    }
                }
                $label = $childRenderer->renderNodes($cnodes);
            }

            return EmbedElement::buildEmbed($url, $label ?? htmlspecialchars($url));
        }

        return new HtmlElement(
            'img',
            [
                'src' => $url,
                'alt' => $node->hasChildren() ? $this->getAltText($node) : false,
            ],
            '',
            true
        );
    }

    // literally lifted from league/commonmark ImageRenderer
    // see: https://github.com/thephpleague/commonmark/blob/7af3307679b2942d825562bfad202a52a03b4513/src/Extension/CommonMark/Renderer/Inline/ImageRenderer.php#L93
    private function getAltText(Image $node): string
    {
        $altText = '';

        foreach ((new NodeIterator($node)) as $n) {
            if ($n instanceof StringContainerInterface) {
                $altText .= $n->getLiteral();
            } elseif ($n instanceof Newline) {
                $altText .= ' ';
            }
        }

        return $altText;
    }
}
