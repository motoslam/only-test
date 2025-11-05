<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Entity\Query;
use Bitrix\Main\Context;
use Bitrix\Main\SystemException;
use Bitrix\Highloadblock\HighloadBlockTable;

class CompanyCarAvailabilityComponent extends CBitrixComponent
{
    private $hlCarBookings;
    private $hlCars;
    private $hlCarModels;
    private $hlComfortCategories;
    private $iblockPositions;
    private $iblockStaff;

    public function __construct($component = null)
    {
        parent::__construct($component);

        // Задаем ID Highload-блоков и Инфоблоков
        $this->hlCarBookings = 1;
        $this->hlCars = 2;
        $this->hlCarModels = 3;
        $this->hlComfortCategories = 4;
        $this->iblockPositions = 5;
        $this->iblockStaff = 6;
    }

    public function executeComponent()
    {
        try {
            $this->checkModules();
            $this->getResult();
            $this->includeComponentTemplate();
        } catch (SystemException $e) {
            ShowError($e->getMessage());
        }
    }

    private function checkModules(): void
    {
        $modules = [
            'iblock' => 'Инфоблоков',
            'highloadblock' => 'Highload-блоков'
        ];

        foreach ($modules as $module => $name) {
            Loader::includeModule($module) || throw new SystemException("Модуль {$name} не установлен.");
        }
    }

    private function getResult()
    {
        global $USER;

        if (!$USER->IsAuthorized()) {
            throw new SystemException('Пользователь не авторизован.');
        }

        $request = Context::getCurrent()->getRequest();
        $dateStartStr = $request->get('date_start');
        $dateEndStr = $request->get('date_end');

        if (!$dateStartStr || !$dateEndStr) {
            $this->arResult['ERROR'] = 'Не переданы параметры date_start и date_end.';
            return;
        }

        try {
            $dateStart = new DateTime($dateStartStr);
            $dateEnd = new DateTime($dateEndStr);
        } catch (\Exception $e) {
            $this->arResult['ERROR'] = 'Неверный формат даты. Используйте формат YYYY-MM-DD HH:MI:SS.';
            return;
        }

        if ($dateEnd <= $dateStart) {
            $this->arResult['ERROR'] = 'Время окончания поездки должно быть больше времени начала.';
            return;
        }

        $userPositionId = $this->getUserPositionId($USER->GetID());
        if (!$userPositionId) {
            $this->arResult['ERROR'] = 'Для вашей должности не настроены доступные автомобили.';
            return;
        }

        $availableCategories = $this->getAvailableCategoriesForPosition($userPositionId);
        if (empty($availableCategories)) {
            $this->arResult['ERROR'] = 'Для вашей должности не найдено доступных категорий комфорта.';
            return;
        }

        $availableCars = $this->getAvailableCars($availableCategories, $dateStart, $dateEnd);

        $this->arResult['DATE_START'] = $dateStartStr;
        $this->arResult['DATE_END'] = $dateEndStr;
        $this->arResult['CARS'] = $availableCars;
    }

    /**
     * Получает ID должности сотрудника
     * @param int $userId
     * @return int|null
     */
    private function getUserPositionId(int $userId): ?int
    {
        $rsStaff = CIBlockElement::GetList(
            [],
            [
                'IBLOCK_ID' => $this->iblockStaff,
                'PROPERTY_USER' => $userId,
                'ACTIVE' => 'Y'
            ],
            false,
            ['nTopCount' => 1],
            ['ID', 'PROPERTY_POSITION']
        );

        if ($staff = $rsStaff->Fetch()) {
            return $staff['PROPERTY_POSITION_VALUE'];
        }

        return null;
    }

    /**
     * Получает массив ID категорий комфорта, доступных для должности (D7)
     * @param int $positionId
     * @return array
     */
    private function getAvailableCategoriesForPosition(int $positionId): array
    {
        $rsPosition = \Bitrix\Iblock\Elements\ElementPositionsTable::getList([
            'select' => ['ID', 'AVAILABLE_CATEGORIES'],
            'filter' => [
                'IBLOCK_ID' => $this->iblockPositions,
                '=ID' => $positionId,
                '=ACTIVE' => 'Y'
            ],
            'limit' => 1
        ]);

        if ($position = $rsPosition->fetch()) {
            if ($position['AVAILABLE_CATEGORIES_VALUE']) {
                if (is_array($position['AVAILABLE_CATEGORIES_VALUE'])) {
                    return $position['AVAILABLE_CATEGORIES_VALUE'];
                }
                return [$position['AVAILABLE_CATEGORIES_VALUE']];
            }
        }

        return [];
    }

    /**
     * Получает список доступных автомобилей
     * @param array $availableCategoryIds
     * @param DateTime $dateStart
     * @param DateTime $dateEnd
     * @return array
     */
    private function getAvailableCars(array $availableCategoryIds, DateTime $dateStart, DateTime $dateEnd): array
    {
        $hlCars = HighloadBlockTable::getById($this->hlCars)->fetch();
        $entityCars = HighloadBlockTable::compileEntity($hlCars);
        $carsDataClass = $entityCars->getDataClass();

        $hlModels = HighloadBlockTable::getById($this->hlCarModels)->fetch();
        $entityModels = HighloadBlockTable::compileEntity($hlModels);
        $modelsDataClass = $entityModels->getDataClass();

        $hlBookings = HighloadBlockTable::getById($this->hlCarBookings)->fetch();
        $entityBookings = HighloadBlockTable::compileEntity($hlBookings);
        $bookingsDataClass = $entityBookings->getDataClass();

        $hlCategories = HighloadBlockTable::getById($this->hlComfortCategories)->fetch();
        $entityCategories = HighloadBlockTable::compileEntity($hlCategories);
        $categoriesDataClass = $entityCategories->getDataClass();

        $bookedCarsSubQuery = $bookingsDataClass::query()
            ->addSelect('UF_CAR')
            ->whereNot(
                Query::filter()
                    ->where('UF_DATE_END', '<=', $dateStart)
                    ->where('UF_DATE_START', '>=', $dateEnd)
            );

        $rsCars = $carsDataClass::getList([
            'select' => [
                'ID',
                'UF_NAME',
                'UF_MODEL',
                'UF_MODEL_NAME' => 'UF_MODEL.UF_NAME',
                'UF_MODEL_CATEGORY' => 'UF_MODEL.UF_COMFORT_CATEGORY',
                'UF_DRIVER'
            ],
            'filter' => [
                '=UF_MODEL.UF_COMFORT_CATEGORY' => $availableCategoryIds,
                '!ID' => $bookedCarsSubQuery
            ],
            'runtime' => [
                new \Bitrix\Main\Entity\ReferenceField(
                    'UF_MODEL',
                    $modelsDataClass,
                    ['=this.UF_MODEL' => 'ref.ID']
                )
            ]
        ]);

        $rsCategories = $categoriesDataClass::getList([
            'select' => ['ID', 'UF_NAME']
        ]);
        $categories = [];
        while ($category = $rsCategories->fetch()) {
            $categories[$category['ID']] = $category['UF_NAME'];
        }

        $availableCars = [];
        while ($car = $rsCars->fetch()) {
            $modelId = $car['UF_MODEL'];
            $driverId = $car['UF_DRIVER'];
            $categoryId = $car['UF_MODEL_CATEGORY'];

            $driverName = '';
            if ($driverId) {
                $rsUser = CUser::GetByID($driverId);
                if ($user = $rsUser->Fetch()) {
                    $driverName = trim($user['NAME'] . ' ' . $user['LAST_NAME']);
                }
            }

            $categoryName = $categories[$car['UF_MODEL_CATEGORY']] ?? '';

            $availableCars[] = [
                'ID' => $car['ID'],
                'NAME' => $car['UF_NAME'],
                'MODEL' => $car['UF_MODEL_NAME'],
                'COMFORT_CATEGORY' => $categoryName,
                'DRIVER' => $driverName,
                'DRIVER_ID' => $driverId,
                'MODEL_ID' => $modelId,
                'CATEGORY_ID' => $categoryId
            ];
        }

        return $availableCars;
    }
}