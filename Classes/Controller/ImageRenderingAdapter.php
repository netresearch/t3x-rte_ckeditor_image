<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\RteCKEditorImage\Controller;

use Netresearch\RteCKEditorImage\Domain\Model\ImageRenderingDto;
use Netresearch\RteCKEditorImage\Service\Exception\NonPublicFileException;
use Netresearch\RteCKEditorImage\Service\ImageAttributeParser;
use Netresearch\RteCKEditorImage\Service\ImageRenderingService;
use Netresearch\RteCKEditorImage\Service\ImageResolverService;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Attribute\AsAllowedCallable;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * TypoScript adapter for image rendering using new service architecture.
 *
 * This adapter bridges TypoScript preUserFunc interface to the modern
 * service-based architecture (ImageResolverService → ImageRenderingService).
 *
 * @author  Lufox Digital GmbH
 * @license AGPL-3.0-or-later
 *
 * @see    https://www.lufox.de/
 */
class ImageRenderingAdapter
{
    /**
     * Same as class name.
     */
    public string $prefixId = 'ImageRenderingAdapter';

    /**
     * Path to this script relative to the extension dir.
     */
    public string $scriptRelPath = 'Classes/Controller/ImageRenderingAdapter.php';

    /**
     * The extension key.
     */
    public string $extKey = 'rte_ckeditor_image';

    /**
     * ContentObjectRenderer from TypoScript.
     */
    protected ?ContentObjectRenderer $cObj = null;

    public function __construct(
        private readonly ImageResolverService $resolverService,
        private readonly ImageRenderingService $renderingService,
        private readonly ImageAttributeParser $attributeParser,
    ) {}

    /**
     * Set ContentObjectRenderer from TypoScript.
     *
     * Called by TYPO3 before invoking preUserFunc methods.
     *
     * @param ContentObjectRenderer $cObj Content object renderer
     */
    public function setContentObjectRenderer(ContentObjectRenderer $cObj): void
    {
        $this->cObj = $cObj;
    }

    /**
     * Render image for standalone <img> tags.
     *
     * TypoScript: lib.parseFunc_RTE.tags.img.preUserFunc
     *
     * IMPORTANT: This handler processes standalone <img> tags and must NOT create
     * figure wrappers. Figure wrappers with captions should only be created by
     * renderFigure() which handles the tags.figure configuration.
     *
     * When CKEditor outputs captioned images, it creates:
     * <figure><img data-caption="X"><figcaption>X</figcaption></figure>
     *
     * If this handler created figure wrappers for data-caption images, parseFunc
     * would produce nested figures (bug #546).
     *
     * @param string|null            $content Content input (not used)
     * @param array<string, mixed>   $conf    TypoScript configuration
     * @param ServerRequestInterface $request Current request
     *
     * @return string Rendered HTML (img tag only, no figure wrapper)
     *
     * @see https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/546
     * @see https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/566
     */
    #[AsAllowedCallable]
    public function renderImageAttributes(?string $content, array $conf, ServerRequestInterface $request): string
    {
        // Get attributes from ContentObjectRenderer (populated by TypoScript tags.img parser)
        $attributes = $this->cObj instanceof ContentObjectRenderer
            ? $this->cObj->parameters
            : [];

        if ($attributes === []) {
            // No attributes - return original content
            return $this->getOriginalImageTag();
        }

        // Skip images without data-htmlarea-file-uid — these are plain <img> tags
        // not inserted via the CKEditor image plugin (e.g., manually authored HTML,
        // screenshots, or external images). Processing them would set 0x0 dimensions
        // because the file resolver can't find a sys_file record.
        // Note: we return the original tag unchanged. The HTMLparser's
        // nonTypoTagStdWrap.HTMLparser.tags.img.fixAttrib configuration still runs
        // after this preUserFunc and unsets data-htmlarea-file-uid,
        // data-htmlarea-file-table, data-title-override and data-alt-override.
        // fixAttrib only handles the attributes it names, so allparams.unset=1
        // removes nothing else. Event handlers and unsafe src values are removed
        // by the HTML sanitizer that parseFunc runs on its result.
        $rawFileUid = $attributes['data-htmlarea-file-uid'] ?? '';
        $fileUid    = is_numeric($rawFileUid) ? (int) $rawFileUid : 0;
        if ($fileUid <= 0) {
            return $this->getOriginalImageTag();
        }

        // CRITICAL FIX for #546 and #566: Skip processing for images with caption.
        // Images with data-caption are part of a <figure> structure and MUST be
        // processed by renderFigure() instead. If we process here, we strip the
        // data-htmlarea-file-uid attribute, preventing renderFigure() from resolving
        // the file later.
        if (isset($attributes['data-caption']) && $attributes['data-caption'] !== '') {
            // SECURITY: the original tag carries the file's public URL. A file in a
            // non-public storage must not be output, whichever handler would render it.
            if ($this->resolverService->isNonPublicFile($fileUid)) {
                return '';
            }

            return $this->getOriginalImageTag();
        }

        // Filter attributes to string values for the resolver
        /** @var array<string, string> $stringAttributes */
        $stringAttributes = array_filter(
            $attributes,
            static fn ($value, $key): bool => is_string($key) && is_string($value),
            ARRAY_FILTER_USE_BOTH,
        );

        // Resolve image to validated DTO
        try {
            $dto = $this->resolverService->resolve($stringAttributes, $conf, $request);
        } catch (NonPublicFileException) {
            // SECURITY: file in a non-public storage - render nothing, not the original tag
            return '';
        }

        if (!$dto instanceof ImageRenderingDto) {
            // Resolution failed - return original content
            return $this->getOriginalImageTag();
        }

        // Render via Fluid templates (passing TypoScript config for template paths)
        return $this->renderingService->render($dto, $request, $conf);
    }

    /**
     * Pre-process inline link content before default typolink handling.
     *
     * TypoScript: lib.parseFunc_RTE.tags.a.preUserFunc
     *
     * This lightweight handler runs as preUserFunc BEFORE the default typolink
     * configuration from fluid_styled_content processes the link. It only strips
     * nested link wrappers from historical double-wrapped data (#667).
     *
     * The default typolink handler (from fluid_styled_content) handles:
     * - t3:// URL resolution
     * - target attribute processing (extTarget for external links)
     * - rel="noreferrer" for target="_blank" links
     * - ATagParams passthrough for all original attributes
     *
     * @param string|null            $content Inner content of the <a> tag (from stdWrap current=1)
     * @param array<string, mixed>   $conf    TypoScript configuration
     * @param ServerRequestInterface $request Current request
     *
     * @return string Pre-processed content for typolink to wrap
     *
     * @see https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/718
     * @see https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/667
     */
    #[AsAllowedCallable]
    public function prepareInlineLinkContent(?string $content, array $conf, ServerRequestInterface $request): string
    {
        if (!is_string($content) || $content === '') {
            return '';
        }

        // Strip nested link wrappers from historical double-wrapped data.
        // When DB has <a><a><img></a></a>, parseFunc's tags.a passes the
        // content between outer <a> and first </a> as currentVal, which
        // includes the inner <a> opening tag.
        return $this->stripNestedLinkWrapper($content);
    }

    /**
     * Render inline links: resolve t3:// URLs and validate protocols.
     *
     * @deprecated since v13.7.0, use prepareInlineLinkContent() as preUserFunc
     *             with the default typolink configuration from fluid_styled_content.
     *
     * @param string|null            $content Content input (not used)
     * @param array<string, mixed>   $conf    TypoScript configuration
     * @param ServerRequestInterface $request Current request
     *
     * @return string Rendered HTML with link wrapper
     *
     * @see https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/659
     */
    #[AsAllowedCallable]
    public function renderInlineLink(?string $content, array $conf, ServerRequestInterface $request): string
    {
        // Get inner content (already processed by tags.img via depth-first recursion)
        $currentVal = $this->cObj instanceof ContentObjectRenderer
            ? $this->cObj->getCurrentVal()
            : null;

        if (!is_string($currentVal) || $currentVal === '') {
            return '';
        }

        // Clean up double-wrapped links: if content starts with <a>, strip the inner <a> wrapper.
        // This occurs when DB has historical <a><a><img></a></a> data — parseFunc's tags.a
        // passes the content between outer <a> and first </a> as currentVal, which includes
        // the inner <a> opening tag. See #667.
        $currentVal = $this->stripNestedLinkWrapper($currentVal);

        // Get link attributes from tag parameters (populated by parseFunc for tags.a)
        $linkAttributes = $this->extractLinkAttributes();

        if (!isset($linkAttributes['href'])) {
            // No href - return content without link wrapper
            return $currentVal;
        }

        // SECURITY: Validate URL protocol to prevent XSS via javascript: and similar
        if (!$this->isAllowedLinkProtocol($linkAttributes['href'])) {
            return $currentVal;
        }

        // Resolve t3:// URLs to actual URLs
        $linkAttributes['href'] = $this->resolveTypo3LinkUrl($linkAttributes['href'], $request);

        // Wrap in <a> tag
        return $this->wrapInLink($currentVal, $linkAttributes);
    }

    /**
     * Render images inside <a> tags (tags.a handler with image parsing).
     *
     * Note: The default TypoScript uses prepareInlineLinkContent() as tags.a.preUserFunc,
     * which lets the default typolink handler from fluid_styled_content process links.
     * This method is kept for backward compatibility with custom TypoScript configurations.
     *
     * IMPORTANT: When tags.a is configured as TEXT with current=1, parseFunc only
     * passes the inner content of the <a> tag, not the wrapper. We must reconstruct
     * the complete <a>...</a> structure using the tag attributes from cObj->parameters.
     *
     * @param string|null            $content Content input (not used)
     * @param array<string, mixed>   $conf    TypoScript configuration
     * @param ServerRequestInterface $request Current request
     *
     * @return string Rendered HTML with processed images wrapped in <a> tag
     */
    #[AsAllowedCallable]
    public function renderImages(?string $content, array $conf, ServerRequestInterface $request): string
    {
        return $this->withoutNonPublicImages($this->renderImagesInLink($conf, $request));
    }

    /**
     * @param array<string, mixed> $conf TypoScript configuration
     */
    private function renderImagesInLink(array $conf, ServerRequestInterface $request): string
    {
        // Get link inner HTML from ContentObjectRenderer
        $linkContent = $this->cObj instanceof ContentObjectRenderer
            ? $this->cObj->getCurrentVal()
            : null;

        if (!is_string($linkContent) || $linkContent === '') {
            return '';
        }

        // Get link attributes from tag parameters (populated by parseFunc for tags.a)
        $linkAttributes = $this->extractLinkAttributes();

        // Parse images from link content
        $parsed = $this->attributeParser->parseLinkWithImages($linkContent);

        if ($parsed['images'] === []) {
            // No images found - reconstruct link with original content
            return $this->wrapInLink($linkContent, $linkAttributes);
        }

        // Process each image and build replacement map
        $replacements = [];
        $occurrences  = $this->countOriginalHtml($parsed['images']);

        foreach ($parsed['images'] as $imageData) {
            // Extract attributes and original HTML from parsed data
            $imageAttributes = $imageData['attributes'] ?? [];
            $originalHtml    = $imageData['originalHtml'] ?? '';

            // Skip images without file UID (external images)
            $fileUid = (int) ($imageAttributes['data-htmlarea-file-uid'] ?? 0);

            if ($fileUid === 0) {
                continue;
            }

            // CRITICAL: Skip block images (those without "image-inline" class).
            // Block images inside <a> tags within <figure> elements should be
            // processed by renderFigure() instead. Only process truly inline images
            // here to avoid interfering with figure rendering.
            // See: https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/580
            $imageClass  = $imageAttributes['class'] ?? '';
            $splitResult = preg_split('/\s+/', $imageClass, -1, PREG_SPLIT_NO_EMPTY);
            $classTokens = is_array($splitResult) ? $splitResult : [];

            if (!in_array('image-inline', $classTokens, true)) {
                // SECURITY: a skipped image keeps its original tag, which carries the
                // file's public URL - remove it if the file is in a non-public storage
                if (
                    $this->resolverService->isNonPublicFile($fileUid)
                    && !$this->removeNonPublicImage($linkContent, $originalHtml, $occurrences, $replacements)
                ) {
                    return '';
                }

                // Not an inline image - skip and let renderFigure handle it
                continue;
            }

            // Images inside links should not create figure wrappers or popup links.
            // - data-caption: Would create figure wrapper, but image is inside <a>, not figure
            // - data-htmlarea-zoom/clickenlarge: Image already wrapped in link, no popup needed
            unset(
                $imageAttributes['data-caption'],
                $imageAttributes['data-htmlarea-zoom'],
                $imageAttributes['data-htmlarea-clickenlarge'],
            );

            // Resolve image to DTO (no link attributes - image is already in a link)
            try {
                $dto = $this->resolverService->resolve($imageAttributes, $conf, $request);
            } catch (NonPublicFileException) {
                // SECURITY: drop the image, keep the link and its other content
                if (!$this->removeNonPublicImage($linkContent, $originalHtml, $occurrences, $replacements)) {
                    return '';
                }

                continue;
            }

            if (!$dto instanceof ImageRenderingDto) {
                continue;
            }

            // Render just the <img> tag (no link wrapper)
            $renderedImg = $this->renderingService->render($dto, $request, $conf);

            // Use original HTML from parser for accurate replacement
            if ($originalHtml !== '') {
                $replacements[$originalHtml] = $renderedImg;
            }
        }

        // Apply replacements to link content
        // Use strtr() instead of str_replace() to prevent collision when one
        // image tag is a substring of another - strtr prioritizes longer keys
        $processedContent = $replacements !== []
            ? strtr($linkContent, $replacements)
            : $linkContent;

        // Reconstruct the <a> wrapper with processed content
        return $this->wrapInLink($processedContent, $linkAttributes);
    }

    /**
     * Schedule an image of a file in a non-public storage for removal from link content.
     *
     * The parser serialises each image itself, so two copies of one image that are
     * spelled differently in the source get the same originalHtml. strtr() then
     * removes only the copies that use that spelling. The image counts as located
     * only if the content holds the spelling at least as often as the parser found
     * images with it.
     *
     * @param string                $content      Link content the replacements are applied to
     * @param string                $originalHtml Image markup as found by the parser
     * @param array<string, int>    $occurrences  Number of parsed images per originalHtml
     * @param array<string, string> $replacements Replacement map, extended by reference
     *
     * @return bool False if the image cannot be located in the content; the caller must
     *              then output nothing for the link, as the image cannot be removed reliably
     */
    private function removeNonPublicImage(string $content, string $originalHtml, array $occurrences, array &$replacements): bool
    {
        if ($originalHtml === '' || substr_count($content, $originalHtml) < ($occurrences[$originalHtml] ?? 1)) {
            return false;
        }

        $replacements[$originalHtml] = '';

        return true;
    }

    /**
     * SECURITY: output nothing if the HTML still holds an image of a file in a
     * non-public storage.
     *
     * Final check on what renderImages() and renderLink() return. It reads the
     * images of the output itself, so it does not depend on how the parser
     * scoped its search or on how the source spelled the image markup.
     */
    private function withoutNonPublicImages(string $html): string
    {
        return $this->containsNonPublicImage($html) ? '' : $html;
    }

    /**
     * SECURITY: true if any image in the HTML belongs to a file in a non-public storage.
     *
     * Guards the paths that output original markup unchanged, so that a second
     * image in that markup cannot carry the URL of a protected file.
     */
    private function containsNonPublicImage(string $html): bool
    {
        foreach ($this->attributeParser->findImageFileUids($html) as $fileUid) {
            if ($this->resolverService->isNonPublicFile($fileUid)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Count the parsed images per originalHtml.
     *
     * @param array<int, array{attributes?: array<string, string>, originalHtml?: string}> $images
     *
     * @return array<string, int>
     */
    private function countOriginalHtml(array $images): array
    {
        $counts = [];

        foreach ($images as $imageData) {
            $originalHtml          = $imageData['originalHtml'] ?? '';
            $counts[$originalHtml] = ($counts[$originalHtml] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * An <img> is an empty tag, so parseFunc hands tags.img no current value and replaces the whole tag
     * with the returned string. Rebuild the tag from its raw attributes to keep the original markup.
     * Callers that pass the tag as the current value instead get it back unchanged.
     */
    private function getOriginalImageTag(): string
    {
        $allParams = $this->cObj instanceof ContentObjectRenderer
            ? ($this->cObj->parameters['allParams'] ?? '')
            : '';

        if (!is_string($allParams) || $allParams === '') {
            return $this->getCurrentValue();
        }

        // Drop only a self-closing slash; a slash that ends an unquoted value belongs to the value.
        $attributes = rtrim(preg_replace('/(?<=["\'\s])\/$/', '', rtrim($allParams)) ?? $allParams);

        return '<img ' . $attributes . ' />';
    }

    /**
     * @return string The current value, or empty string if unavailable
     */
    private function getCurrentValue(): string
    {
        $currentVal = $this->cObj instanceof ContentObjectRenderer
            ? $this->cObj->getCurrentVal()
            : null;

        return is_string($currentVal) ? $currentVal : '';
    }

    /**
     * Wrap content in an <a> tag with the given attributes.
     *
     * @param string               $content    Content to wrap
     * @param array<string,string> $attributes Link attributes (href, target, class, etc.)
     *
     * @return string Complete <a>...</a> HTML
     */
    private function wrapInLink(string $content, array $attributes): string
    {
        if ($attributes === [] || !isset($attributes['href'])) {
            // No link attributes or no href - return content as-is
            return $content;
        }

        // SECURITY: Validate URL protocol to prevent XSS via javascript: and similar.
        if (!$this->isAllowedLinkProtocol($attributes['href'])) {
            return $content;
        }

        $attrParts = [];

        foreach ($attributes as $name => $value) {
            // Skip empty values
            if ($value === '') {
                continue;
            }

            // Escape attribute value for HTML safety
            $attrParts[] = sprintf('%s="%s"', htmlspecialchars($name), htmlspecialchars($value));
        }

        if ($attrParts === []) {
            return $content;
        }

        return '<a ' . implode(' ', $attrParts) . '>' . $content . '</a>';
    }

    /**
     * Extract link attributes from ContentObjectRenderer parameters.
     *
     * Filters to string-only key/value pairs for type safety.
     * Same extraction pattern as renderImages() uses for cObj->parameters.
     *
     * @return array<string,string> Link attributes (href, target, class, etc.)
     */
    private function extractLinkAttributes(): array
    {
        $linkAttributes = [];

        if ($this->cObj instanceof ContentObjectRenderer) {
            foreach ($this->cObj->parameters as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $linkAttributes[$key] = $value;
                }
            }
        }

        return $linkAttributes;
    }

    /**
     * Strip nested <a> wrapper from content when it exclusively wraps an <img> tag.
     *
     * Handles historical double-wrapped data: <a outer><a inner><img></a></a>
     * parseFunc's tags.a collects content up to the first </a>, so currentVal
     * may be: <a class="..." href="..."><img ...> (with or without closing </a>).
     * This method strips the inner <a> wrapper, leaving only the <img>.
     *
     * Conservative: only strips when the entire content is <a ...><img ...></a>
     * — does not affect text links or mixed content.
     *
     * @param string $html Inner content that may contain a nested <a> wrapper
     *
     * @return string Content with nested <a> wrapper stripped, or original if no match
     *
     * @see https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/667
     */
    private function stripNestedLinkWrapper(string $html): string
    {
        $stripped = preg_replace(
            '/^\s*<a\b[^>]*>\s*(<img\b[^>]*(?:\s*\/)?>)\s*(?:<\/a>)?\s*$/i',
            '$1',
            $html,
        );

        return is_string($stripped) ? $stripped : $html;
    }

    /**
     * Render link elements containing images (externalBlocks handler).
     *
     * Note: The default TypoScript uses prepareInlineLinkContent() as tags.a.preUserFunc,
     * which lets the default typolink handler from fluid_styled_content process links.
     * This method is kept for backward compatibility with custom TypoScript configurations.
     *
     * This handler receives the COMPLETE <a>...</a> HTML including all inner content.
     * Unlike tags.a which only receives inner content after recursive processing,
     * externalBlocks.a with callRecursive=0 preserves the full link structure.
     *
     * @param string|null            $content Full <a>...</a> HTML from externalBlocks
     * @param array<string, mixed>   $conf    TypoScript configuration
     * @param ServerRequestInterface $request Current request
     *
     * @return string Processed HTML with images rendered
     */
    #[AsAllowedCallable]
    public function renderLink(?string $content, array $conf, ServerRequestInterface $request): string
    {
        return $this->withoutNonPublicImages($this->renderLinkWithImages($content, $conf, $request));
    }

    /**
     * @param array<string, mixed> $conf TypoScript configuration
     */
    private function renderLinkWithImages(?string $content, array $conf, ServerRequestInterface $request): string
    {
        // Get link HTML from either content param or cObj->getCurrentVal()
        $linkHtml = $content;

        if (!is_string($linkHtml) || $linkHtml === '') {
            $linkHtml = $this->cObj instanceof ContentObjectRenderer
                ? $this->cObj->getCurrentVal()
                : null;
        }

        if (!is_string($linkHtml) || $linkHtml === '') {
            return '';
        }

        // Check if this is actually a link element
        if (!str_contains($linkHtml, '<a ') && !str_contains($linkHtml, '<a>')) {
            // Not a link - return original content
            return $linkHtml;
        }

        // Parse the link to extract attributes and inner content
        $parsed         = $this->attributeParser->parseLinkWithImages($linkHtml);
        $linkAttributes = $parsed['link'];
        $images         = $parsed['images'];

        // If no images found, still resolve t3:// links and validate protocols before returning.
        // When used via externalBlocks.a (custom TypoScript), this handler must resolve
        // t3:// links explicitly and validate protocols for text-only links.
        // See: https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/606
        if ($images === []) {
            if (isset($linkAttributes['href'])) {
                // SECURITY: Validate protocol for text-only links (defense-in-depth).
                // When used via externalBlocks.a, this is the sole handler for <a> tags,
                // so we must validate protocols ourselves to block javascript:/data: etc.
                if (!$this->isAllowedLinkProtocol($linkAttributes['href'])) {
                    return $this->extractLinkInnerContent($linkHtml);
                }

                // Resolve t3:// URLs that would normally be resolved by tags.a processing
                if (str_starts_with($linkAttributes['href'], 't3://')) {
                    $linkAttributes['href'] = $this->resolveTypo3LinkUrl($linkAttributes['href'], $request);
                    $innerContent           = $this->extractLinkInnerContent($linkHtml);

                    if ($innerContent !== '') {
                        return $this->wrapInLink($innerContent, $linkAttributes);
                    }
                }
            }

            return $linkHtml;
        }

        // Extract inner content from link (everything between <a...> and </a>)
        $innerContent = $this->extractLinkInnerContent($linkHtml);

        if ($innerContent === '') {
            return $linkHtml;
        }

        // Process each image and build replacement map
        $replacements = [];
        $occurrences  = $this->countOriginalHtml($images);

        foreach ($images as $imageData) {
            $imageAttributes = $imageData['attributes'] ?? [];
            $originalHtml    = $imageData['originalHtml'] ?? '';

            // Skip images without file UID (external images or already processed)
            $fileUid = (int) ($imageAttributes['data-htmlarea-file-uid'] ?? 0);

            if ($fileUid === 0) {
                continue;
            }

            // Skip block images - only process inline images in links
            $imageClass  = $imageAttributes['class'] ?? '';
            $splitResult = preg_split('/\s+/', $imageClass, -1, PREG_SPLIT_NO_EMPTY);
            $classTokens = is_array($splitResult) ? $splitResult : [];

            if (!in_array('image-inline', $classTokens, true)) {
                // SECURITY: a skipped image keeps its original tag, which carries the
                // file's public URL - remove it if the file is in a non-public storage
                if (
                    $this->resolverService->isNonPublicFile($fileUid)
                    && !$this->removeNonPublicImage($innerContent, $originalHtml, $occurrences, $replacements)
                ) {
                    return '';
                }

                continue;
            }

            // Remove attributes that shouldn't apply to images in links
            unset(
                $imageAttributes['data-caption'],
                $imageAttributes['data-htmlarea-zoom'],
                $imageAttributes['data-htmlarea-clickenlarge'],
            );

            // Resolve and render the image
            try {
                $dto = $this->resolverService->resolve($imageAttributes, $conf, $request);
            } catch (NonPublicFileException) {
                // SECURITY: drop the image, keep the link and its other content
                if (!$this->removeNonPublicImage($innerContent, $originalHtml, $occurrences, $replacements)) {
                    return '';
                }

                continue;
            }

            if (!$dto instanceof ImageRenderingDto) {
                continue;
            }

            $renderedImg = $this->renderingService->render($dto, $request, $conf);

            if ($originalHtml !== '') {
                $replacements[$originalHtml] = $renderedImg;
            }
        }

        // Apply replacements to inner content
        $processedContent = $replacements !== []
            ? strtr($innerContent, $replacements)
            : $innerContent;

        // Resolve t3:// links (needed when used via externalBlocks.a custom TypoScript)
        if (isset($linkAttributes['href'])) {
            $linkAttributes['href'] = $this->resolveTypo3LinkUrl($linkAttributes['href'], $request);
        }

        // Reconstruct the link with processed content
        return $this->wrapInLink($processedContent, $linkAttributes);
    }

    /**
     * Resolve TYPO3 internal link references (t3://) to actual URLs.
     *
     * @param string                 $url     The URL to resolve
     * @param ServerRequestInterface $request Current request
     *
     * @return string Resolved URL, or original URL if resolution fails
     */
    private function resolveTypo3LinkUrl(string $url, ServerRequestInterface $request): string
    {
        // URI schemes are case-insensitive (RFC 3986, section 3.1)
        if (!str_starts_with(strtolower($url), 't3://') || !$this->cObj instanceof ContentObjectRenderer) {
            return $url;
        }

        $this->cObj->setRequest($request);
        $resolved = $this->cObj->typoLink_URL(['parameter' => $url]);

        return $resolved !== '' ? $resolved : $url;
    }

    /**
     * Validate URL protocol using an allowlist approach.
     *
     * SECURITY: Only explicitly allowed protocols are permitted (defense-in-depth).
     *
     * Allowed: http:, https:, mailto:, tel:, t3:, relative paths, anchors
     * Blocked: javascript:, vbscript:, data:, file:, and all others
     *
     * @see ImageResolverService::validateLinkUrl() for the equivalent in the resolver path
     */
    private function isAllowedLinkProtocol(string $url): bool
    {
        $trimmedUrl = trim($url);

        if ($trimmedUrl === '') {
            return false;
        }

        $lowercaseUrl = strtolower($trimmedUrl);

        // Allow relative paths and anchors
        if (str_starts_with($lowercaseUrl, '/') || str_starts_with($lowercaseUrl, '#') || str_starts_with($lowercaseUrl, '?')) {
            return true;
        }

        // Check for protocol separator
        $colonPos = strpos($lowercaseUrl, ':');
        $slashPos = strpos($lowercaseUrl, '/');

        // No colon = no protocol = relative path
        if ($colonPos === false) {
            return true;
        }

        // Colon after slash = part of path, not protocol
        if ($slashPos !== false && $slashPos < $colonPos) {
            return true;
        }

        // Check against allowlist — keep in sync with ImageResolverService::ALLOWED_LINK_PROTOCOLS
        $allowedProtocols = ['http:', 'https:', 'mailto:', 'tel:', 't3:'];

        foreach ($allowedProtocols as $protocol) {
            if (str_starts_with($lowercaseUrl, $protocol)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract inner content from a link HTML string.
     *
     * @param string $linkHtml Full <a>...</a> HTML
     *
     * @return string Inner content (everything between opening and closing tags)
     */
    private function extractLinkInnerContent(string $linkHtml): string
    {
        // Use regex to extract content between <a...> and </a>
        if (preg_match('/<a[^>]*>(.*)<\/a>/is', $linkHtml, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    /**
     * Render figure-wrapped images with caption support.
     *
     * TypoScript: lib.parseFunc_RTE.externalBlocks.figure.stdWrap.preUserFunc
     *
     * Handles CKEditor 5 output format: <figure><img/><figcaption>...</figcaption></figure>
     * And linked images: <figure><a href="..."><img/></a><figcaption>...</figcaption></figure>
     * Extracts caption from figcaption element and link attributes from anchor wrapper.
     *
     * @param string|null            $content Content input (not used)
     * @param array<string, mixed>   $conf    TypoScript configuration
     * @param ServerRequestInterface $request Current request
     *
     * @return string Rendered HTML
     *
     * @see https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/555
     */
    #[AsAllowedCallable]
    public function renderFigure(?string $content, array $conf, ServerRequestInterface $request): string
    {
        // Get figure HTML from either:
        // 1. First parameter $content (externalBlocks.stdWrap.preUserFunc context)
        // 2. ContentObjectRenderer->getCurrentVal() (tags.figure context)
        $figureHtml = $content;

        if (!is_string($figureHtml) || $figureHtml === '') {
            $figureHtml = $this->cObj instanceof ContentObjectRenderer
                ? $this->cObj->getCurrentVal()
                : null;
        }

        if (!is_string($figureHtml) || $figureHtml === '') {
            return '';
        }

        // Check if this is actually a figure with an image
        if (!$this->attributeParser->hasFigureWrapper($figureHtml)) {
            // Not a figure-wrapped image (e.g. table figure, media figure).
            // Re-process the INNER content through parseFunc_RTE so that nested
            // image figures, standalone images, and t3:// links get handled.
            // We must strip the outer <figure> tags first — otherwise parseFunc_RTE's
            // externalBlocks.figure would re-capture the same outer figure and call
            // renderFigure() again, causing infinite recursion.
            // @see https://github.com/lufox-digital/t3x-rte_ckeditor_image/issues/698
            if (
                $this->cObj instanceof ContentObjectRenderer
                && preg_match('/^(<figure\b[^>]*>)([\s\S]*)(<\/figure>\s*)$/i', trim($figureHtml), $matches) === 1
            ) {
                $this->cObj->setRequest($request);
                $processedInner = $this->cObj->parseFunc($matches[2], null, '< lib.parseFunc_RTE');

                return $matches[1] . $processedInner . $matches[3];
            }

            return $figureHtml;
        }

        // Parse figure to extract image attributes, caption, link attributes, and figure class
        $parsed          = $this->attributeParser->parseFigureWithCaption($figureHtml);
        $imageAttributes = $parsed['attributes'];
        $caption         = $parsed['caption'];
        $linkAttributes  = $parsed['link'];
        $figureClass     = $parsed['figureClass'] ?? '';
        $figureWidth     = $parsed['figureWidth'] ?? '';

        // Skip images without file UID (external images)
        $fileUid = (int) ($imageAttributes['data-htmlarea-file-uid'] ?? 0);

        if ($fileUid === 0) {
            // No file UID - return original content, unless another image in it is blocked
            return $this->containsNonPublicImage($figureHtml) ? '' : $figureHtml;
        }

        // Add caption from figcaption to attributes, overriding any existing data-caption
        // Figcaption takes precedence as it's the visible element in the editor
        // This also ensures backward compatibility with content that has figcaption but no data-caption
        if ($caption !== '') {
            $imageAttributes['data-caption'] = $caption;
        }

        // Resolve t3:// links before passing to service
        if ($linkAttributes !== [] && isset($linkAttributes['href'])) {
            $linkAttributes['href'] = $this->resolveTypo3LinkUrl($linkAttributes['href'], $request);
        }

        // Pass link attributes to resolver if image is wrapped in <a>
        // This ensures the correct template (LinkWithCaption) is selected
        $linkAttributesOrNull = $linkAttributes !== [] ? $linkAttributes : null;
        $figureClassOrNull    = $figureClass !== '' ? $figureClass : null;
        $figureWidthOrNull    = $figureWidth !== '' ? $figureWidth : null;

        // Resolve image to validated DTO. The figcaption markup is sanitized by
        // the resolver; t3:// links inside it are resolved like the image link.
        try {
            $dto = $this->resolverService
                ->withFigureCaption(
                    $parsed['captionHtml'] ?? '',
                    fn (string $url): string => $this->resolveTypo3LinkUrl($url, $request),
                )
                ->resolve($imageAttributes, $conf, $request, $linkAttributesOrNull, $figureClassOrNull, $figureWidthOrNull);
        } catch (NonPublicFileException) {
            // SECURITY: file in a non-public storage - drop the whole figure
            // (image, link and caption), not only the image
            return '';
        }

        if (!$dto instanceof ImageRenderingDto) {
            // Resolution failed - return original content, unless another image in it is blocked
            return $this->containsNonPublicImage($figureHtml) ? '' : $figureHtml;
        }

        // Render via Fluid templates (will use LinkWithCaption.html if link and caption present)
        return $this->renderingService->render($dto, $request, $conf);
    }
}
