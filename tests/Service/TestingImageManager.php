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
        WwwHttpClientFactory $wwwHttpClientFactory,
        int $imageDownloadMaxBytes,
        int $imageMaxPixels,
    ) {
        $this->innerImageManager = new ImageManager($storageUrl, $publicUploadsFilesystem, $mimeTypeGuesser, $validator, $logger, $loggerEx, $settings, $formattingExtensionRuntime, $imageCompressionQuality, $imagineCacheManager, $entityManager, $wwwHttpClientFactory, $imageDownloadMaxBytes, $imageMaxPixels);
    }

    public function setKibbyPath(string $kibbyPath): void
    {
        $this->kibbyPath = $kibbyPath;
    }

    public function store(string $source, string $filePath): bool
    {
        return $this->innerImageManager->store($source, $filePath);
    }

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

    public function getFilePathAndName(string $file): array
    {
        return $this->innerImageManager->getFilePathAndName($file);
    }

    public function getFilePath(string $file): string
    {
        return $this->innerImageManager->getFilePath($file);
    }

    public function getFileName(string $file): string
    {
        return $this->innerImageManager->getFileName($file);
    }

    public function remove(string $path): void
    {
        $this->innerImageManager->remove($path);
    }

    public function getPath(Image $image): string
    {
        return $this->innerImageManager->getPath($image);
    }

    public function getUrl(?Image $image): ?string
    {
        return $this->innerImageManager->getUrl($image);
    }

    public function getMimetype(Image $image): string
    {
        return $this->innerImageManager->getMimetype($image);
    }

    public function deleteOrphanedFiles(ImageRepository $repository, bool $dryRun, array $ignoredPaths): iterable
    {
        foreach ($this->innerImageManager->deleteOrphanedFiles($repository, $dryRun, $ignoredPaths) as $deletedPath) {
            yield $deletedPath;
        }
    }

    public function compressUntilSize(string $filePath, string $extension, int $maxBytes): bool
    {
        return $this->innerImageManager->compressUntilSize($filePath, $extension, $maxBytes);
    }
}
