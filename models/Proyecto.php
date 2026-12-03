<?php

namespace app\models;

use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

class Proyecto extends ActiveRecord {
  public const ACTIVO = 1;
  public const INACTIVO = 0;

  public static function tableName(): string {
    return '{{%proyectos}}';
  }

  public static function activos(): ActiveQuery {
    return static::find()->where(['status' => self::ACTIVO]);
  }

  public static function buscarActivo(string $identificador): ?self {
    $campo = ctype_digit($identificador) ? 'id' : 'clave';
    return static::activos()->andWhere([$campo => $identificador])->one();
  }

  public function rules(): array {
    return [
      [['clave', 'nombre', 'schema', 'url'], 'trim'],
      [['clave', 'nombre', 'schema', 'url', 'status'], 'required'],
      ['clave', 'string', 'max' => 64],
      ['clave', 'match', 'pattern' => '/\A(?![0-9]+\z)[a-z0-9][a-z0-9_-]*\z/',
        'message' => 'Empieza con una letra minúscula o un número. Usa letras minúsculas, números, guiones o guiones bajos y evita las claves compuestas solo por números.'],
      ['nombre', 'string', 'max' => 150],
      ['schema', 'string', 'max' => 64],
      ['schema', 'match', 'pattern' => '/\A[A-Za-z0-9_]+\z/',
        'message' => 'Usa únicamente letras, números y guiones bajos.'],
      ['clave', 'unique'],
      ['schema', 'unique'],
      ['url', 'string', 'max' => 2048],
      ['url', 'url', 'validSchemes' => ['https', 'http']],
      ['url', 'match', 'pattern' => '/[?#]/', 'not' => true,
        'message' => 'Ingresa la URL base sin parámetros ni fragmento.'],
      ['status', 'in', 'range' => [self::ACTIVO, self::INACTIVO]],
    ];
  }

  public function attributeLabels(): array {
    return [
      'clave' => 'Clave del proyecto',
      'nombre' => 'Nombre',
      'schema' => 'Base de datos MySQL',
      'url' => 'URL base completa',
      'status' => 'Estado',
    ];
  }

  public function datosParaReportes(): array {
    return [
      'id' => $this->clave,
      'nombre' => $this->nombre,
      'schema' => $this->schema,
      'url' => $this->url,
    ];
  }
}
