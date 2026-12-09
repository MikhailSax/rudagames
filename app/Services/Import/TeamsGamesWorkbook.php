<?php

namespace App\Services\Import;

use App\Support\RussianPhone;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Throwable;

final class TeamsGamesWorkbook
{
    private const REQUIRED = ['Команда', 'Телефон', 'Продукт', 'Пакет', 'Дата игры', 'Игроков сыграло', 'Выручка за команду'];

    /**
     * @return list<array<string, mixed>>
     */
    public function read(string $path): array
    {
        $calendar = Date::getExcelCalendar();
        try {
            $reader = IOFactory::createReaderForFile($path);
            if (! $reader instanceof Xls && ! $reader instanceof Xlsx) {
                throw new InvalidArgumentException('Допустимые форматы книги: XLS и XLSX.');
            }
            $sheets = $reader->listWorksheetNames($path);
            $reader->setLoadSheetsOnly($sheets[0] ?? []);
            $book = $reader->load($path);
            $sheet = $book->getSheet(0);
            $rows = $sheet->toArray(null, true, false, true);
        } catch (Throwable $error) {
            Date::setExcelCalendar($calendar);
            throw new InvalidArgumentException('Не удалось прочитать первый лист книги Excel.', previous: $error);
        }

        try {
            $columns = array_map(fn ($value): string => trim((string) $value), $rows[1] ?? []);
            unset($rows[1]);
            $missing = array_diff(self::REQUIRED, $columns);
            if ($missing !== []) {
                throw new InvalidArgumentException('Нет обязательных колонок: '.implode(', ', $missing).'.');
            }
            $named = array_filter($columns);
            if (count($named) !== count(array_unique($named))) {
                throw new InvalidArgumentException('В книге есть повторяющиеся заголовки колонок.');
            }

            $dateColumn = array_search('Дата игры', $columns, true);
            $parsed = [];
            foreach ($rows as $number => $row) {
                if (! array_filter($row, fn ($value): bool => $value !== null && trim((string) $value) !== '')) {
                    continue;
                }
                $data = [];
                foreach ($named as $letter => $name) {
                    $data[$name] = trim((string) ($row[$letter] ?? ''));
                }
                $style = $sheet->getStyle($dateColumn.$number)->getNumberFormat()->getFormatCode();
                $parsed[] = $this->parseRow($number, $data, $style);
            }

            return $parsed;
        } finally {
            $book->disconnectWorksheets();
            Date::setExcelCalendar($calendar);
        }
    }

    /**
     * @param  array<string, string>  $data
     * @return array<string, mixed>
     */
    private function parseRow(int $number, array $data, string $dateStyle): array
    {
        $row = ['row' => $number, 'team' => $data['Команда'], 'game' => $data['Пакет']];
        $values = [
            'Команда' => ['team', $this->text($data['Команда'])],
            'Телефон' => ['phone', RussianPhone::digits($data['Телефон'])],
            'Продукт' => ['product', $this->text($data['Продукт'])],
            'Категория' => ['category', $this->text(($data['Категория'] ?? '') ?: 'Без категории')],
            'Пакет' => ['game', $this->text($data['Пакет'])],
            'Дата игры' => ['played_at', $this->date($data['Дата игры'], $dateStyle)],
            'Игроков сыграло' => ['players', ctype_digit($data['Игроков сыграло']) && (int) $data['Игроков сыграло'] <= 255
                ? (int) $data['Игроков сыграло'] : null],
            'Выручка за команду' => ['revenue', $this->money($data['Выручка за команду'])],
        ];
        foreach ($values as $column => [$key, $value]) {
            if ($value === null) {
                return $row + [
                    'status' => 'error',
                    'column' => $column,
                    'value' => $data[$column],
                    'reason' => match ($column) {
                        'Дата игры' => 'Укажите существующую дату с местным временем начала, например 03.01.2027 19:00.',
                        'Телефон' => 'Укажите действительный российский телефон.',
                        'Игроков сыграло' => 'Укажите целое число от 0 до 255.',
                        'Выручка за команду' => 'Укажите сумму от 0 до 99 999 999,99 ₽ с точностью до копейки.',
                        default => 'Введите текст длиной от 1 до 255 символов.',
                    },
                ];
            }
            $row[$key] = $value;
        }

        return $row + [
            'captain' => $this->text($data['Имя капитана'] ?? ''),
            'email' => $this->text($data['Почта'] ?? ''),
        ];
    }

    private function text(string $value): ?string
    {
        return $value !== '' && mb_strlen($value) <= 255 ? $value : null;
    }

    private function money(string $value): ?string
    {
        $value = str_replace([' ', "\u{00a0}", "\u{202f}", ','], ['', '', '', '.'], $value);

        return preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $value)
            ? number_format((float) $value, 2, '.', '') : null;
    }

    private function date(string $value, string $style): ?string
    {
        if (is_numeric($value)) {
            $serial = (float) $value;
            $style = preg_replace('/"[^"]*"|\\\\./', '', $style) ?? '';
            if ($serial < 61 || $serial >= 2957003
                || (floor($serial) === $serial && ! preg_match('/[hs]/i', $style))) {
                return null;
            }

            return Date::excelToDateTimeObject($serial)->format('Y-m-d H:i:s');
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{1,2}):(\d{2})(?::(\d{2}))?$/D', $value, $parts)) {
            [, $year, $month, $day] = $parts;
        } elseif (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4}) +(\d{1,2}):(\d{2})(?::(\d{2}))?$/D', $value, $parts)) {
            [, $day, $month, $year] = $parts;
        } else {
            return null;
        }

        $hour = (int) $parts[4];
        $minute = (int) $parts[5];
        $second = (int) ($parts[6] ?? 0);
        if ((int) $year < 1000 || ! checkdate((int) $month, (int) $day, (int) $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }
}
