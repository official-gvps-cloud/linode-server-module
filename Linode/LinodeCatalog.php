<?php

namespace Modules\Servers\Linode;

/**
 * What a Linode account offers: regions, instance types and images.
 *
 * The product form and the provisioning code both read from here, so a plan
 * is described once - id, label, specs, price - and the same description
 * reaches the admin drop-down and the service record.
 */
final class LinodeCatalog
{
    /** @var array<string, array<int, array>> */
    private array $memo = [];

    public function __construct(private readonly LinodeClient $api)
    {
    }

    /**
     * Regions that can host Linodes, cheapest to type.
     *
     * @return array<int, array{id: string, label: string, country: string, status: string}>
     */
    public function regions(): array
    {
        return $this->memo['regions'] ??= collect($this->fetch('regions'))
            ->filter(fn ($region) => in_array('Linodes', (array) ($region['capabilities'] ?? ['Linodes']), true))
            ->map(fn ($region) => [
                'id' => (string) ($region['id'] ?? ''),
                'label' => (string) ($region['label'] ?? ($region['id'] ?? '')),
                'country' => (string) ($region['country'] ?? ''),
                'status' => (string) ($region['status'] ?? 'ok'),
            ])
            ->filter(fn ($region) => $region['id'] !== '')
            ->sortBy('label')
            ->values()
            ->all();
    }

    /**
     * Instance types (plans), with the specs and the base monthly price.
     *
     * @return array<int, array{id: string, label: string, class: string, memory: int, vcpus: int, disk: int, transfer: int, monthly: float, hourly: float}>
     */
    public function types(): array
    {
        return $this->memo['types'] ??= collect($this->fetch('linode/types'))
            ->map(fn ($type) => [
                'id' => (string) ($type['id'] ?? ''),
                'label' => (string) ($type['label'] ?? ($type['id'] ?? '')),
                'class' => (string) ($type['class'] ?? 'standard'),
                'memory' => (int) ($type['memory'] ?? 0),
                'vcpus' => (int) ($type['vcpus'] ?? 0),
                'disk' => (int) ($type['disk'] ?? 0),
                'transfer' => (int) ($type['transfer'] ?? 0),
                'monthly' => (float) ($type['price']['monthly'] ?? 0),
                'hourly' => (float) ($type['price']['hourly'] ?? 0),
            ])
            ->filter(fn ($type) => $type['id'] !== '')
            ->sortBy([['monthly', 'asc'], ['id', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Deployable images: public distributions and the account's own images.
     *
     * @return array<int, array{id: string, label: string, vendor: string, size: int, deprecated: bool, is_public: bool}>
     */
    public function images(): array
    {
        return $this->memo['images'] ??= collect($this->fetch('images'))
            ->filter(fn ($image) => ($image['status'] ?? 'available') === 'available')
            ->map(fn ($image) => [
                'id' => (string) ($image['id'] ?? ''),
                'label' => (string) ($image['label'] ?? ($image['id'] ?? '')),
                'vendor' => (string) ($image['vendor'] ?? ''),
                'size' => (int) ($image['size'] ?? 0),
                'deprecated' => (bool) ($image['deprecated'] ?? false),
                // Older API versions omit it; the linode/ namespace is public.
                'is_public' => (bool) ($image['is_public'] ?? str_starts_with((string) ($image['id'] ?? ''), 'linode/')),
            ])
            ->filter(fn ($image) => $image['id'] !== '')
            ->sortBy('label')
            ->values()
            ->all();
    }

    /**
     * The images a customer can actually deploy: public distributions,
     * available, not deprecated, and not one of Linode's public
     * Kubernetes/LKE images (those belong to the managed service, not a VPS
     * order). The account's own images are never offered - they can hold
     * another customer's or the operator's private data.
     *
     * @return array<int, array{id: string, label: string, vendor: string, size: int, deprecated: bool, is_public: bool}>
     */
    public function deployableImages(): array
    {
        return $this->memo['deployable_images'] ??= array_values(array_filter(
            $this->images(),
            fn ($image) => $image['is_public']
                && ! $image['deprecated']
                && preg_match('/\b(kubernetes|kube|lke)\b/i', $image['id'].' '.$image['label']) !== 1
        ));
    }

    /**
     * @return array<string, string> id => label
     */
    public function regionOptions(): array
    {
        return collect($this->regions())
            ->mapWithKeys(fn ($region) => [$region['id'] => $region['label'].' ('.$region['id'].')'])
            ->all();
    }

    /**
     * @return array<string, string> id => label
     */
    public function typeOptions(): array
    {
        return collect($this->types())
            ->mapWithKeys(fn ($type) => [$type['id'] => sprintf(
                '%s · %d vCPU · %s RAM · %s disk · $%s/mo',
                $type['label'],
                $type['vcpus'],
                $this->memoryLabel($type['memory']),
                $this->diskLabel($type['disk']),
                number_format($type['monthly'], 2)
            )])
            ->all();
    }

    /**
     * @return array<string, string> id => label
     */
    public function imageOptions(): array
    {
        return collect($this->images())
            ->mapWithKeys(fn ($image) => [$image['id'] => $image['label'].($image['deprecated'] ? ' (deprecated)' : '')])
            ->all();
    }

    /**
     * What a customer may be offered: no deprecated and no Kubernetes/LKE
     * images.
     *
     * @return array<string, string> id => label
     */
    public function deployableImageOptions(): array
    {
        return collect($this->deployableImages())
            ->mapWithKeys(fn ($image) => [$image['id'] => $image['label']])
            ->all();
    }

    public function findType(string $id): ?array
    {
        foreach ($this->types() as $type) {
            if ($type['id'] === $id) {
                return $type;
            }
        }

        return null;
    }

    public function findRegion(string $id): ?array
    {
        foreach ($this->regions() as $region) {
            if ($region['id'] === $id) {
                return $region;
            }
        }

        return null;
    }

    public function memoryLabel(int $mb): string
    {
        return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1, '.', ''), '0'), '.').' GB' : $mb.' MB';
    }

    public function diskLabel(int $mb): string
    {
        return $mb >= 1024 ? round($mb / 1024).' GB' : $mb.' MB';
    }

    /**
     * @return array<int, array>
     */
    private function fetch(string $path): array
    {
        $result = $this->api->all($path);

        return $result['ok'] ? $result['data'] : [];
    }
}
