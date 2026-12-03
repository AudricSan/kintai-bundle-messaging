<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Kintai\Bundles\Messaging\Http\MessagingController;

// Chargé dans le groupe du noyau : préfixe /extensions/messaging, noms bundle.messaging.*, middlewares web, auth et bundle.
// Le middleware ne vérifie que « droit détenu quelque part » : la participation à la conversation et le périmètre par
// magasin sont revérifiés dans `Messagerie` (un non-participant reçoit 404).
Route::get('/', [MessagingController::class, 'index'])->middleware('permission:messaging.view')->name('index');
Route::get('/nouveau', [MessagingController::class, 'create'])->middleware('permission:messaging.send')->name('create');
Route::post('/', [MessagingController::class, 'store'])->middleware('permission:messaging.send')->name('store');
Route::get('/{fil}', [MessagingController::class, 'show'])->middleware('permission:messaging.view')->whereNumber('fil')->name('show');
Route::post('/{fil}/repondre', [MessagingController::class, 'reply'])->middleware('permission:messaging.send')->whereNumber('fil')->name('reply');
Route::post('/{fil}/masquer', [MessagingController::class, 'hide'])->middleware('permission:messaging.delete')->whereNumber('fil')->name('hide');
Route::post('/{fil}/messages/{message}/supprimer', [MessagingController::class, 'destroyMessage'])->middleware('permission:messaging.delete')->whereNumber(['fil', 'message'])->name('destroy-message');
