<?php

use app\models\Proyecto;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

$this->title = $proyecto->isNewRecord ? 'Nuevo proyecto' : 'Editar proyecto';
?>
<div class="col-lg-8 col-xl-6 py-4">
  <h1 class="mb-4"><?= Html::encode($this->title) ?></h1>

  <?php $form = ActiveForm::begin(); ?>
  <?= $form->field($proyecto, 'nombre')->textInput(['maxlength' => true]) ?>
  <?= $form->field($proyecto, 'clave')->textInput(['maxlength' => true])
    ->hint('Identificador utilizado por las integraciones, por ejemplo tec_cdvictoria.') ?>
  <?= $form->field($proyecto, 'schema')->textInput(['maxlength' => true])
    ->hint('Nombre de la base MySQL del proyecto donde se consultan los reportes.') ?>
  <?= $form->field($proyecto, 'url')->input('url', ['maxlength' => 2048])
    ->hint('Dirección de la instalación, por ejemplo https://dominio.example/plantel.') ?>
  <?= $form->field($proyecto, 'status')->dropDownList([
    Proyecto::ACTIVO => 'Activo',
    Proyecto::INACTIVO => 'Inactivo',
  ]) ?>
  <div class="d-flex gap-2">
    <?= Html::submitButton('Guardar', ['class' => 'btn btn-primary']) ?>
    <?= Html::a('Cancelar', ['index'], ['class' => 'btn btn-outline-secondary']) ?>
  </div>
  <?php ActiveForm::end(); ?>
</div>
