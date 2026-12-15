<?php
require($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_before.php");

global $DB;

if (!CModule::IncludeModule("iblock")) {
    die("Модуль Инфоблоков не подключен");
}

@ini_set('memory_limit', '512M');
@set_time_limit(600);

$IBLOCK_ID = 7;

// Путь к файлу бэкапа (должен лежать в корне сайта)
$BACKUP_FILE = $_SERVER["DOCUMENT_ROOT"] . "/local/content-ai/data.json";

if (!file_exists($BACKUP_FILE)) {
    die("Ошибка: Файл mirrors_backup.json не найден в корне сайта!");
}

$jsonContent = file_get_contents($BACKUP_FILE);
$backupData = json_decode($jsonContent, true);

if (json_last_error() !== JSON_ERROR_NONE || !is_array($backupData)) {
    die("Ошибка парсинга JSON: " . json_last_error_msg());
}

echo "<h1>Восстановление из бэкапа</h1>";
echo "<p>Записей в бэкапе: <b>" . count($backupData) . "</b></p><hr>";

$restoredCount = 0;
$errorCount = 0;
$skippedCount = 0;

foreach ($backupData as $item) {
    $eid = intval($item['ID']);
    if (!$eid) continue;

    $fieldsToUpdate = [];
    $propsToUpdate = [];

    // 1. Детальное описание (восстанавливаем только если оно НЕ пустое в бэкапе)
    if (!empty($item['DETAIL_TEXT'])) {
        $fieldsToUpdate['DETAIL_TEXT'] = "'" . $DB->ForSQL($item['DETAIL_TEXT']) . "'";
        $fieldsToUpdate['DETAIL_TEXT_TYPE'] = isset($item['DETAIL_TEXT_TYPE']) ? "'" . $DB->ForSQL($item['DETAIL_TEXT_TYPE']) . "'" : "'html'";
    }

    // 2. Свойства
    if (!empty($item['PROPERTIES']) && is_array($item['PROPERTIES'])) {
        foreach ($item['PROPERTIES'] as $propCode => $propValue) {
            // Пропускаем системные поля
            if (in_array($propCode, ['ID', 'NAME', 'DETAIL_TEXT'])) continue;

            // ГЛАВНОЕ ИСПРАВЛЕНИЕ: Пропускаем null, пустые строки и массивы с null
            if ($propValue === null || $propValue === '') continue;
            if (is_array($propValue) && (empty($propValue) || $propValue[0] === null)) continue;

            // Для множественных свойств склеиваем в строку через запятую
            if (is_array($propValue)) {
                $cleanValues = array_filter($propValue, function ($x) {
                    return $x !== null && $x !== '';
                });
                if (!empty($cleanValues)) {
                    $propsToUpdate[$propCode] = implode(', ', $cleanValues);
                }
            } else {
                $propsToUpdate[$propCode] = $propValue;
            }
        }
    }

    // Сохраняем, только если есть что сохранять
    if (!empty($fieldsToUpdate) || !empty($propsToUpdate)) {
        try {
            // Обновляем описание в основной таблице элементов
            if (!empty($fieldsToUpdate)) {
                $sets = [];
                foreach ($fieldsToUpdate as $k => $v) $sets[] = "$k = $v";
                $DB->Query("UPDATE b_iblock_element SET " . implode(', ', $sets) . " WHERE ID = $eid AND IBLOCK_ID = $IBLOCK_ID");
            }

            // Обновляем свойства в таблице значений
            if (!empty($propsToUpdate)) {
                // Сначала получаем ID свойств по их кодам
                $codesToFind = array_keys($propsToUpdate);
                $safeCodes = array_map(function ($c) use ($DB) {
                    return "'" . $DB->ForSQL($c) . "'";
                }, $codesToFind);

                $resProps = $DB->Query("SELECT ID, CODE FROM b_iblock_property WHERE CODE IN (" . implode(',', $safeCodes) . ") AND IBLOCK_ID = $IBLOCK_ID");
                $propIdsMap = [];
                while ($row = $resProps->Fetch()) {
                    $propIdsMap[$row['CODE']] = $row['ID'];
                }

                foreach ($propsToUpdate as $code => $val) {
                    if (!isset($propIdsMap[$code])) continue;

                    $pid = $propIdsMap[$code];
                    $safeVal = "'" . $DB->ForSQL($val) . "'";

                    $check = $DB->Query("SELECT ID FROM b_iblock_element_property WHERE IBLOCK_ELEMENT_ID=$eid AND IBLOCK_PROPERTY_ID=$pid LIMIT 1")->Fetch();

                    if ($check) {
                        $DB->Query("UPDATE b_iblock_element_property SET VALUE=$safeVal WHERE ID=" . $check['ID']);
                    } else {
                        $DB->Query("INSERT INTO b_iblock_element_property (IBLOCK_ELEMENT_ID, IBLOCK_PROPERTY_ID, VALUE) VALUES ($eid, $pid, $safeVal)");
                    }
                }
            }

            echo "<span style='color:green'>✔ ID {$eid} восстановлен</span><br>";
            $restoredCount++;
        } catch (Exception $e) {
            echo "<span style='color:red'>✖ ID {$eid} ошибка: " . htmlspecialchars($e->getMessage()) . "</span><br>";
            $errorCount++;
        }
    } else {
        echo "<span style='color:gray'>⏭ ID {$eid} пропущен (нет данных для восстановления)</span><br>";
        $skippedCount++;
    }
}

echo "<hr><h3>Итог:</h3>";
echo "<p>Восстановлено: <b>{$restoredCount}</b></p>";
echo "<p>Пропущено: <b>{$skippedCount}</b></p>";
echo "<p>Ошибок: <b>{$errorCount}</b></p>";
echo "<p style='color:red'><b>ВАЖНО:</b> После выполнения удалите этот файл!</p>";
