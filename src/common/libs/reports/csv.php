<?php
/**
 * Starts sending a CSV file to the browser
 *
 * @param resource|null $out set to what it is written to, to close at the end
 * @return callable writes a row, given as an array of cells
 */
function csvStart(string $filename, &$out = null): callable
{
    header("Content-Type: text/csv; charset=utf-8");
    header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
    header("Cache-Control: no-store");
    $out = fopen("php://output", "w");
    fwrite($out, "\xEF\xBB\xBF"); //So Excel reads it as UTF-8
    return function ($row) use ($out) {
        //Cells starting with these would run as formulas in a spreadsheet
        fputcsv($out, array_map(function ($cell) {
            $cell = (string) $cell;
            return (strlen($cell) > 0 and in_array($cell[0], ["=", "+", "-", "@", "\t", "\r"]) and !is_numeric($cell)) ? "'" . $cell : $cell;
        }, $row));
    };
}
