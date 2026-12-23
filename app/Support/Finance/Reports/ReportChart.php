<?php

namespace App\Support\Finance\Reports;

/**
 * Line chart as an embedded SVG image, which browsers and the PDF renderer show alike.
 */
class ReportChart
{
    private const WIDTH = 700;

    private const HEIGHT = 150;

    /**
     * @param  list<array{label: string, value: float}>  $points
     */
    public static function line(array $points): string
    {
        $values = array_column($points, 'value');
        $min = (float) min($values);
        $max = (float) max($values);
        $span = $max - $min ?: max(1.0, abs($max) * 0.1);
        $last = max(1, count($points) - 1);
        $x = fn (int $index): float => round(4 + $index / $last * (self::WIDTH - 8), 1);
        $y = fn (float $value): float => round(8 + ($max - $value) / $span * (self::HEIGHT - 16), 1);
        $path = implode(' ', array_map(fn (int $index) => $x($index).','.$y($values[$index]), array_keys($values)));
        $grid = '';

        foreach ([8, self::HEIGHT / 2, self::HEIGHT - 8] as $line) {
            $grid .= '<line x1="4" x2="'.(self::WIDTH - 4).'" y1="'.$line.'" y2="'.$line.'" stroke="#e5e7eb" stroke-width="1"/>';
        }

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.self::WIDTH.'" height="'.self::HEIGHT.'" viewBox="0 0 '.self::WIDTH.' '.self::HEIGHT.'">'.$grid
            .'<polyline points="'.$path.'" fill="none" stroke="#2a78d6" stroke-width="2"/>'
            .'<circle cx="'.$x(count($values) - 1).'" cy="'.$y((float) end($values)).'" r="4" fill="#2a78d6"/></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
