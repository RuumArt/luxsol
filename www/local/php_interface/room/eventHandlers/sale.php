<?php

AddEventHandler('sale', 'OnSaleStatusOrderChange', ['\Room\Events\SaleHandlers', 'OnSaleStatusOrderChange']);

// Приведение почтового индекса к пяти цифрам и пометка неизвестных индексов
AddEventHandler('sale', 'OnSaleOrderBeforeSaved', ['\Room\Events\SaleHandlers', 'OnSaleOrderBeforeSaved']);

// Checkout stores surname separately from IS_PAYER; native buyer search reads the user profile.
\Bitrix\Main\EventManager::getInstance()->addEventHandler(
    'sale', 'OnSaleOrderSaved', ['\Room\Tools\BuyerSurnameSync', 'onOrderSaved']
);
