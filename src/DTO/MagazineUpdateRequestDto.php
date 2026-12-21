<?php

declare(strict_types=1);

namespace App\DTO;

use App\Repository\ImageRepository;
use OpenApi\Attributes as OA;

#[OA\Schema()]
class MagazineUpdateRequestDto
{
    public ?int $iconId = null;
    public ?string $title = null;
    public ?string $description = null;
    #[OA\Property(description: 'This field is deprecated. Only changing existing rules is supported. Adding rules to a magazine that did not have any previously will throw a BadRequestException.', deprecated: true)]
    public ?string $rules = null;
    public ?bool $isAdult = null;
    public ?bool $isPostingRestrictedToMods = null;
    public ?bool $discoverable = null;
    public ?bool $indexable = null;

    public function mergeIntoDto(MagazineDto $dto, ImageRepository $imageRepository): MagazineDto
    {
        $dto->icon = null !== $this->iconId ? $imageRepository->find($this->iconId) : $dto->icon;
        $dto->title = $this->title ?? $dto->title;
        $dto->description = $this->description ?? $dto->description;
        $dto->rules = $this->rules ?? $dto->rules;
        $dto->isAdult = null === $this->isAdult ? $this->isAdult : $dto->isAdult;
        $dto->isPostingRestrictedToMods = $this->isPostingRestrictedToMods ?? $dto->isPostingRestrictedToMods;
        $dto->discoverable = $this->discoverable ?? $dto->discoverable ?? true;
        $dto->indexable = $this->indexable ?? $dto->indexable ?? true;

        return $dto;
    }
}
