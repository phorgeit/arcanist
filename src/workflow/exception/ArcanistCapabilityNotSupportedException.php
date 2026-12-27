<?php

final class ArcanistCapabilityNotSupportedException extends Exception {

  public function __construct(
    ArcanistRepositoryAPI $api,
    ?string $capability = null) {

    $name = $api->getSourceControlSystemName();

    if ($capability !== null) {
      $message = pht(
        "This repository API ('%s') does not support the requested '.
        'capability '%s'.",
        $name,
        $capability);
    } else {
      $message = pht(
        "This repository API ('%s') does not support the requested capability.",
        $name);
    }
    parent::__construct($message);
  }

}
