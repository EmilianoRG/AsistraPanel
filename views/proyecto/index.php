<?php

use app\models\Proyecto;
use yii\grid\GridView;
use yii\helpers\Html;

$this->title = 'Proyectos';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 py-4">
  <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
  <?= Html::a('Nuevo proyecto', ['crear'], ['class' => 'btn btn-primary']) ?>
</div>

<?= GridView::widget([
  'dataProvider' => $dataProvider,
  'options' => ['class' => 'table-responsive'],
  'tableOptions' => ['class' => 'table table-striped align-middle'],
  'columns' => [
    'id',
    'nombre',
    'clave',
    'schema',
    ['attribute' => 'url', 'contentOptions' => ['class' => 'text-break']],
    [
      'attribute' => 'status',
      'value' => static function (Proyecto $proyecto): string {
        return (int)$proyecto->status === Proyecto::ACTIVO ? 'Activo' : 'Inactivo';
      },
    ],
    [
      'format' => 'raw',
      'value' => static function (Proyecto $proyecto): string {
        return Html::a('Editar', ['editar', 'id' => $proyecto->id], ['class' => 'btn btn-sm btn-outline-primary']);
      },
    ],
  ],
]) ?>
