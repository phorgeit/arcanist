<?php

abstract class ArcanistArcWorkflow
  extends ArcanistWorkflow {

  public function supportsToolset(ArcanistToolset $toolset) {
    $key = $toolset->getToolsetKey();
    return ($key === ArcanistArcToolset::TOOLSETKEY);
  }



/* -(  Toolsets )------------------------------------------------------------ */
  // To make migration easier, forbid workflows from overriding some irrelevant
  // methods.

  final public function requiresConduit() {
    // TOOLSETS remove when done migrating to toolsets.
    return false;
  }

  final public function requiresAuthentication() {
    // TOOLSETS remove when done migrating to toolsets.
    return false;
  }

  final public function requiresWorkingCopy() {
    // TOOLSETS remove when done migrating to toolsets.
    return false;
  }

  final public function desiresWorkingCopy() {
    // TOOLSETS remove when done migrating to toolsets.
    return false;
  }

  final public function requiresRepositoryAPI() {
    // TOOLSETS remove when done migrating to toolsets.
    return false;
  }

  final public function desiresRepositoryAPI() {
  // TOOLSETS remove when done migrating to toolsets.
    return false;
  }

}
