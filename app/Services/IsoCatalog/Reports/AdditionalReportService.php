<?php

namespace App\Services\IsoCatalog\Reports;

use App\Services\IsoCatalog\RecordScopeService;
use App\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * M14.2 shared base for the 3 additive reports.
 *
 * It reuses the frozen M12.6 CSV/XLSX generation, exact-column contract,
 * permission check, filters and header/footer metadata, but resolves its
 * definitions from AdditionalReportRegistry and renders PDF through the
 * additive AdditionalPdfReportRenderer. No M12.6 file is changed.
 */
abstract class AdditionalReportService extends AbstractReportService
{
    public function __construct(
        RecordScopeService $scopeService,
        PdfReportRenderer $pdfRenderer,
        protected readonly AdditionalPdfReportRenderer $additionalPdfRenderer,
    ) {
        parent::__construct($scopeService, $pdfRenderer);
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $definition = AdditionalReportRegistry::REPORTS[$this->reportId] ?? null;
        if ($definition === null) {
            throw new \DomainException("Unknown M14.2 report {$this->reportId}.");
        }

        return $definition;
    }

    /** @return array<string, string> */
    public function columnLabels(): array
    {
        $labels = [];
        $prefix = (string) ($this->definition()['label_prefix'] ?? '');
        foreach ($this->getColumns() as $column) {
            $key = $prefix !== '' ? $prefix . '.' . $column : 'flinkiso.fields.' . $column;
            $labels[$column] = $this->translate($key, ucwords(str_replace('_', ' ', $column)));
        }

        return $labels;
    }

    public function generatePdf(User $user, array $filters = []): string
    {
        return $this->additionalPdfRenderer->render($this->build($user, $filters), $user);
    }

    /**
     * Resolve M14.2 keys normally first, then from the additive Greek file.
     * The frozen lang/el/flinkiso.php must stay at exactly the 422 manifest
     * keys because GreekReservationSeeder verifies that contract.
     */
    protected function translate(string $key, string $fallback): string
    {
        // Check the additive file first: for Greek the frozen main file cannot
        // hold these keys, and parent::translate() would otherwise fall back to
        // English before the supplemental file is consulted.
        $supplemental = $this->supplementalTranslations();
        if (isset($supplemental[$key]) && trim((string) $supplemental[$key]) !== '') {
            return (string) $supplemental[$key];
        }

        return parent::translate($key, $fallback);
    }

    /** @var array<string, array<string, string>> */
    private static array $supplementalCache = [];

    /** @return array<string, string> */
    private function supplementalTranslations(): array
    {
        $locale = (string) app()->getLocale();
        if (isset(self::$supplementalCache[$locale])) {
            return self::$supplementalCache[$locale];
        }

        $path = base_path('resources/translations/m14/' . $locale . '.php');
        $flat = [];
        if (is_file($path)) {
            $tree = require $path;
            if (is_array($tree)) {
                $this->flatten($tree, 'flinkiso', $flat);
            }
        }

        return self::$supplementalCache[$locale] = $flat;
    }

    /** @param array<string, mixed> $node @param array<string, string> $out */
    private function flatten(array $node, string $prefix, array &$out): void
    {
        foreach ($node as $key => $value) {
            $path = $prefix . '.' . $key;
            if (is_array($value)) {
                $this->flatten($value, $path, $out);
            } elseif (is_string($value)) {
                $out[$path] = $value;
            }
        }
    }

    abstract public function applyFilters(Builder $query, array $filters): Builder;
}
