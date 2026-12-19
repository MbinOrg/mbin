<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Image;
use App\Factory\WwwHttpClientFactory;
use App\Repository\ImageRepository;
use App\Service\ImageManager;
use App\Service\ImageManagerInterface;
use App\Service\SettingsManager;
use App\Twig\Runtime\FormattingExtensionRuntime;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Mime\MimeTypesInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Cache\CacheInterface;

#[When(env: 'test')]
class TestingImageManager implements ImageManagerInterface
{
    private ImageManager $innerImageManager;
    private string $kibbyPath;

    public function __construct(
        string $storageUrl,
        #[Target('publicUploadsFilesystem')]
        FilesystemOperator $publicUploadsFilesystem,
        MimeTypesInterface $mimeTypeGuesser,
        ValidatorInterface $validator,
        LoggerInterface $logger,
        #[WithMonologChannel('extended_error')]
        LoggerInterface $loggerEx,
        SettingsManager $settings,
        FormattingExtensionRuntime $formattingExtensionRuntime,
        float $imageCompressionQuality,
        CacheManager $imagineCacheManager,
        EntityManagerInterface $entityManager,
        CacheInterface $cache,
        WwwHttpClientFactory $wwwHttpClientFactory,
    ) {
        $this->innerImageManager = new ImageManager($storageUrl, $publicUploadsFilesystem, $mimeTypeGuesser, $validator, $logger, $loggerEx, $settings, $formattingExtensionRuntime, $imageCompressionQuality, $imagineCacheManager, $entityManager, $cache, $wwwHttpClientFactory);
    }

    public function setKibbyPath(string $kibbyPath): void
    {
        $this->kibbyPath = $kibbyPath;
    }

    #[\Override]
    public function store(string $source, string $filePath): bool
    {
        return $this->innerImageManager->store($source, $filePath);
    }

    #[\Override]
    public function download(string $url): ?string
    {
        // always return a copy of the kibby image path
        if (!file_exists(\dirname($this->kibbyPath).'/copy')) {
            mkdir(\dirname($this->kibbyPath).'/copy');
        }
        $tmpPath = \dirname($this->kibbyPath).'/copy/'.bin2hex(random_bytes(32)).'.png';
        $srcPath = \dirname($this->kibbyPath).'/'.basename($this->kibbyPath, '.png').'.png';
        if (!file_exists($srcPath)) {
            throw new \Exception('For some reason the kibby image got deleted');
        }
        copy($srcPath, $tmpPath);

        return $tmpPath;
    }

    #[\Override]
    public function getFilePathAndName(string $file): array
    {
        return $this->innerImageManager->getFilePathAndName($file);
    }

    #[\Override]
    public function getFilePath(string $file): string
    {
        return $this->innerImageManager->getFilePath($file);
    }

    #[\Override]
    public function getFileName(string $file): string
    {
        return $this->innerImageManager->getFileName($file);
    }

    #[\Override]
    public function remove(string $path): void
    {
        $this->innerImageManager->remove($path);
    }

    #[\Override]
    public function getPath(Image $image): string
    {
        return $this->innerImageManager->getPath($image);
    }

    #[\Override]
    public function getUrl(?Image $image): ?string
    {
        return $this->innerImageManager->getUrl($image);
    }

    #[\Override]
    public function getMimetype(Image $image): string
    {
        return $this->innerImageManager->getMimetype($image);
    }

    #[\Override]
    public function deleteOrphanedFiles(ImageRepository $repository, bool $dryRun, array $ignoredPaths): iterable
    {
        foreach ($this->innerImageManager->deleteOrphanedFiles($repository, $dryRun, $ignoredPaths) as $deletedPath) {
            yield $deletedPath;
        }
    }

    #[\Override]
    public function compressUntilSize(string $filePath, string $extension, int $maxBytes): bool
    {
        return $this->innerImageManager->compressUntilSize($filePath, $extension, $maxBytes);
    }

    #[\Override]
    public function isImageResource(string $url, bool $byPath = true, bool $byContentType = true): bool
    {
        return $this->innerImageManager->isImageResource($url, $byPath, $byContentType);
    }
}
