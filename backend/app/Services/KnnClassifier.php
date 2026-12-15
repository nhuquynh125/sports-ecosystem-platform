<?php

namespace App\Services;

use InvalidArgumentException;
use LogicException;

/**
 * Dependency-free K-Nearest-Neighbours classifier.
 *
 *  - Features are standardised (z-score) with the mean/std of the training set, so every feature
 *    contributes on the same scale (standardised Euclidean distance).
 *  - Missing features (null / absent) are skipped; the squared distance is averaged over the
 *    features both vectors share, so partially filled profiles stay comparable.
 *  - The k nearest samples vote with weight 1 / (distance + offset).
 *  - Laplace smoothing gives every label a small prior, so the ranking always covers all labels
 *    (ties between non-voting labels are broken by their nearest-sample distance).
 */
final class KnnClassifier
{
    /** @var array<string,float> */
    private array $mean = [];

    /** @var array<string,float> */
    private array $std = [];

    /** @var list<array{label:int|string, z:array<string,float>}> */
    private array $samples = [];

    /** @var list<int|string> */
    private array $labels = [];

    /** @param list<string> $features */
    public function __construct(
        private readonly array $features,
        private readonly int $k = 5,
        private readonly float $distanceOffset = 0.25,
        private readonly float $smoothing = 0.5,
    ) {}

    /** @param list<array{label:int|string, vector:array<string,float|null>}> $samples */
    public function fit(array $samples): self
    {
        if (count($samples) < $this->k) {
            throw new InvalidArgumentException("KNN needs at least {$this->k} training samples.");
        }

        foreach ($this->features as $feature) {
            $values = [];
            foreach ($samples as $sample) {
                $v = $sample['vector'][$feature] ?? null;
                if ($v !== null) {
                    $values[] = (float) $v;
                }
            }
            $n = count($values);
            if ($n === 0) {
                $this->mean[$feature] = 0.0;
                $this->std[$feature] = 1.0;

                continue;
            }
            $mean = array_sum($values) / $n;
            $variance = array_sum(array_map(fn (float $v) => ($v - $mean) ** 2, $values)) / $n;
            $this->mean[$feature] = $mean;
            $this->std[$feature] = $variance > 1e-12 ? sqrt($variance) : 1.0;
        }

        $this->samples = [];
        $labels = [];
        foreach ($samples as $sample) {
            $this->samples[] = ['label' => $sample['label'], 'z' => $this->standardize($sample['vector'])];
            $labels[$sample['label']] = true;
        }
        $this->labels = array_keys($labels);

        return $this;
    }

    /**
     * @param  array<string,float|null>  $vector
     * @return list<array{label:int|string, confidence:float, votes:int, nearest_distance:float}>
     *                                                                                            every label, best first; confidences sum to ~100
     */
    public function rank(array $vector): array
    {
        if ($this->samples === []) {
            throw new LogicException('Classifier has not been fitted.');
        }
        $query = $this->standardize($vector);
        if ($query === []) {
            throw new InvalidArgumentException('The query vector has no usable features.');
        }

        $scored = [];
        $nearest = [];
        foreach ($this->samples as $i => $sample) {
            $d = $this->distance($query, $sample['z']);
            if ($d === null) {
                continue;
            }
            $scored[] = [$d, $i, $sample['label']];
            $nearest[$sample['label']] = min($nearest[$sample['label']] ?? INF, $d);
        }
        usort($scored, fn ($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        $weights = [];
        $votes = [];
        foreach (array_slice($scored, 0, $this->k) as [$d, , $label]) {
            $weights[$label] = ($weights[$label] ?? 0.0) + 1.0 / ($d + $this->distanceOffset);
            $votes[$label] = ($votes[$label] ?? 0) + 1;
        }

        $total = array_sum($weights) + $this->smoothing * count($this->labels);
        $rows = [];
        foreach ($this->labels as $label) {
            if (! isset($nearest[$label])) {
                continue;
            }
            $rows[] = [
                'label' => $label,
                'confidence' => round((($weights[$label] ?? 0.0) + $this->smoothing) / $total * 100, 1),
                'votes' => $votes[$label] ?? 0,
                'nearest_distance' => round($nearest[$label], 4),
            ];
        }
        usort($rows, fn ($a, $b) => $b['confidence'] <=> $a['confidence'] ?: $a['nearest_distance'] <=> $b['nearest_distance']);

        return $rows;
    }

    /** @return array<string,float> z-scores of the features that are present */
    private function standardize(array $vector): array
    {
        $z = [];
        foreach ($this->features as $feature) {
            $v = $vector[$feature] ?? null;
            if ($v !== null) {
                $z[$feature] = ((float) $v - $this->mean[$feature]) / $this->std[$feature];
            }
        }

        return $z;
    }

    /** Root-mean-square difference over shared features (null when nothing is shared). */
    private function distance(array $a, array $b): ?float
    {
        $sum = 0.0;
        $n = 0;
        foreach ($a as $feature => $za) {
            if (isset($b[$feature])) {
                $sum += ($za - $b[$feature]) ** 2;
                $n++;
            }
        }

        return $n > 0 ? sqrt($sum / $n) : null;
    }
}
