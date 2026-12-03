<?php

namespace app\controllers;

use app\models\Proyecto;
use Yii;
use yii\data\ActiveDataProvider;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\NotFoundHttpException;

class ProyectoController extends Controller {
  public function behaviors(): array {
    return [
      'access' => [
        'class' => AccessControl::class,
        'rules' => [['allow' => true, 'roles' => ['@']]],
      ],
      'verbs' => [
        'class' => VerbFilter::class,
        'actions' => [
          'index' => ['GET'],
          'crear' => ['GET', 'POST'],
          'editar' => ['GET', 'POST'],
        ],
      ],
    ];
  }

  public function actionIndex(): string {
    return $this->render('index', [
      'dataProvider' => new ActiveDataProvider([
        'query' => Proyecto::find(),
        'sort' => ['defaultOrder' => ['nombre' => SORT_ASC, 'id' => SORT_ASC]],
      ]),
    ]);
  }

  public function actionCrear() {
    return $this->guardar(new Proyecto(['status' => Proyecto::ACTIVO]));
  }

  public function actionEditar($id) {
    if (!is_string($id) || !ctype_digit($id) || !($proyecto = Proyecto::findOne(['id' => $id]))) {
      throw new NotFoundHttpException('Proyecto no encontrado.');
    }

    return $this->guardar($proyecto);
  }

  private function guardar(Proyecto $proyecto) {
    if ($proyecto->load($this->request->post()) && $proyecto->save()) {
      Yii::$app->session->setFlash('success', 'Proyecto guardado.');
      return $this->redirect(['index']);
    }

    return $this->render('formulario', ['proyecto' => $proyecto]);
  }
}
