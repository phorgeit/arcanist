<?php

interface ArcanistConfigurationProvider {

  public function getConfigFromAnySource(string $key);

}
