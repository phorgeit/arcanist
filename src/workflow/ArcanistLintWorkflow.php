<?php

/**
 * Runs lint rules on changes.
 */
final class ArcanistLintWorkflow extends ArcanistArcWorkflow {

  const DEFAULT_SEVERITY = ArcanistLintSeverity::SEVERITY_ADVICE;

  public function getWorkflowName() {
    return 'lint';
  }

  public function getWorkflowInformation() {
    $help = pht(<<<EOTEXT
          Supports: git, svn, hg
          Run static analysis on changes to check for mistakes. If no files
          are specified, lint will be run on all files which have been modified.
EOTEXT
      );

    return $this->newWorkflowInformation()
      ->setHelp($help)
      ->addExample('**lint** [__options__] [__paths__]')
      ->addExample('**lint** [__options__] --rev [__rev__]');
  }

  /**
   * @return array<ArcanistWorkflowArgument>
   */
  public function getWorkflowArguments() {
    return array(
      $this->newWorkflowArgument('lintall')
        ->setHelp(pht(
          'Show all lint warnings, not just those on changed lines. When '.
          'paths are specified, this is the default behavior.')),
      $this->newWorkflowArgument('rev')
      // This used to have a "supports: git, hg", but this feature wasn't
      // ported to toolsets.
        ->setParameter('revision')
        ->setHelp(pht('Lint changes since a specific revision.')),
      $this->newWorkflowArgument('output')
        ->setParameter('format')
        ->setDefault(ArcanistConsoleLintRenderer::RENDERERKEY)
        ->setHelp(pht('Select an output format.')),
      $this->newWorkflowArgument('outfile')
        ->setParameter('path')
        ->setHelp(pht(
          'Output the linter results to a file. Defaults to stdout.')),
      $this->newWorkflowArgument('engine')
        ->setParameter('classname')
        ->setHelp(pht('Override configured lint engine for this project.')),
      $this->newWorkflowArgument('apply-patches')
        ->setHelp(pht(
          'Apply patches suggested by lint to the working copy without '.
          'prompting.')),
      $this->newWorkflowArgument('never-apply-patches')
        ->setConflicts(array('apply-patches'))
        ->setHelp(pht('Never apply patches suggested by lint.')),
      $this->newWorkflowArgument('amend-all')
        ->setHelp(pht(
          'When linting git repositories, amend HEAD with all patches '.
          'suggested by lint without prompting.')),
      $this->newWorkflowArgument('amend-autofixes')
        ->setHelp(pht(
          'When linting git repositories, amend HEAD with autofix '.
          'patches suggested by lint without prompting.')),
      $this->newWorkflowArgument('everything')
        ->setConflicts(array('rev'))
        ->setHelp(pht(
          'Lint all tracked files in the working copy. Ignored files and '.
          'untracked files will not be linted.')),
      $this->newWorkflowArgument('severity')
        ->setParameter('string')
        ->setDefault(self::DEFAULT_SEVERITY)
        ->setHelp(pht(
          "Set minimum message severity. One of: %s. Defaults to '%s'.",
          sprintf(
            "'%s'",
            implode(
              "', '",
              array_keys(ArcanistLintSeverity::getLintSeverities()))),
          self::DEFAULT_SEVERITY)),
      $this->newWorkflowArgument('paths')
        ->setWildcard(true),
    );
  }

  protected function runWorkflow() {

    $rev = $this->getArgument('rev');
    $paths = $this->getArgument('paths');
    $everything = $this->getArgument('everything');
    if ($everything && $paths) {
      throw new ArcanistUsageException(
        pht(
          'You can not specify paths with %s. The %s flag lints every '.
          'tracked file in the working copy.',
          '--everything',
          '--everything'));
    }

    if ($rev !== null) {
      $this->parseBaseCommitArgument(array($rev));
    }

    /** @var ArcanistLintExecutor */
    $executor = id(new ArcanistLintExecutor())
      ->setWorkflow($this)
      ->setOverrideEngineClass($this->getArgument('engine'))
      ->setMinimumSeverity($this->getArgument('severity'));


    // Sometimes, we hide low-severity messages which occur on lines which
    // were not changed. This is the default behavior when you run "arc lint"
    // with no arguments: if you touched a file, but there was already some
    // minor warning about whitespace or spelling elsewhere in the file, you
    // don't need to correct it.

    // In other modes, notably "arc lint <file>", this is not the default
    // behavior. If you ask us to lint a specific file, we show you all the
    // lint messages in the file.

    // You can change this behavior with various flags, including "--lintall",
    // "--rev", and "--everything".
    if ($this->getArgument('lintall')) {
      $lint_all = true;
    } else if ($rev !== null) {
      $lint_all = false;
    } else if ($paths || $everything) {
      $lint_all = true;
    } else {
      $lint_all = false;
    }

    if ($everything) {
      $paths = iterator_to_array($this->getRepositoryAPI()->getAllFiles());
    } else {
      $paths = $this->selectPathsForWorkflow($paths, $rev);
    }

    $executor
      ->setIsLowNoiseMode(!$lint_all)
      ->setPaths($paths);


    if ($this->getArgument('never-apply-patches')) {
      $executor->setApplyPatchStrategy('never');
    }
    if ($this->getArgument('apply-patches')) {
      $executor->setApplyPatchStrategy('always');
    }

    $should_amend = false;
    $amend_without_prompt = false;
    $amend_autofix_without_prompt = false;

    if ($this->getArgument('amend-all')) {
      $should_amend = true;
      $amend_without_prompt = true;
    }

    if ($this->getArgument('amend-autofixes')) {
      $should_amend = true;
      $amend_autofix_without_prompt = true;
    }

    $executor
      ->setShouldAmendChanges($should_amend)
      ->setShouldAmendAutofixesWithoutPrompt($amend_autofix_without_prompt)
      ->setShouldAmendWithoutPrompt($amend_without_prompt);


    $renderer_key = $this->getArgument('output');
    $renderers = ArcanistLintRenderer::getAllRenderers();
    if (!isset($renderers[$renderer_key])) {
      throw new ArcanistUsageException(
        pht(
          'Lint renderer "%s" is unknown. Supported renderers are: %s.',
          $renderer_key,
          implode(', ', array_keys($renderers))));
    }
    $renderer = $renderers[$renderer_key];

    $out_path = $this->getArgument('outfile');
    if ($out_path !== null) {
      $tmp = new TempFile();
      $renderer->setOutputPath((string)$tmp);
    } else {
      $tmp = null;
    }

    $executor->setRenderer($renderer);
    unset($renderer);

    try {
      return $executor->execute();
    } finally {
      if ($tmp) {
        Filesystem::rename($tmp, $out_path);
      }
    }
  }

  protected function failFastWhenCallingLegacyMethods() {
    return true;
  }

}
