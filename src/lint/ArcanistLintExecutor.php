<?php

/**
 * This is the heart of the Lint workflow. Invoked from `arc lint` and
 * `arc diff`. `arc lint` and `arc linters` are the CLIs for this.
 *
 * This API is unstable.
 *
 * @task lint  collecting issues
 * @task render display issues
 * @task apply applying patches (write to disk)
 * @task amend committing change to VCS
 */
final class ArcanistLintExecutor extends Phobject {

  const RESULT_OKAY       = 0;
  const RESULT_WARNINGS   = 1;
  const RESULT_ERRORS     = 2;
  const RESULT_SKIP       = 3;

  const DEFAULT_SEVERITY = ArcanistLintSeverity::SEVERITY_ADVICE;

  private $unresolvedMessages;

  private $shouldAmendChanges = false;
  private $shouldAmendWithoutPrompt = false;
  private $shouldAmendAutofixesWithoutPrompt = false;

  private $applyStrategy = 'prompt';

  private $lowNoiseMode;
  private $changedLines = array();

  /** @var ArcanistWorkflow */
  private $workflow;
  private $workingCopy;
  private $overrideEngineClass;
  private $paths = array();
  private $minimumSeverity;

  private $renderer;


  public function setWorkflow(ArcanistWorkflow $workflow) {
    $this->workflow = $workflow;
    return $this;
  }

  /** @task amend */
  public function setShouldAmendChanges($should_amend) {
    $this->shouldAmendChanges = $should_amend;
    return $this;
  }

  /** @task amend */
  public function setShouldAmendWithoutPrompt($should_amend) {
    $this->shouldAmendWithoutPrompt = $should_amend;
    return $this;
  }

  /** @task amend */
  public function setShouldAmendAutofixesWithoutPrompt($should_amend) {
    $this->shouldAmendAutofixesWithoutPrompt = $should_amend;
    return $this;
  }

  /** @task apply */
  public function setApplyPatchStrategy($strategy) {
    switch ($strategy) {
      case 'prompt':
      case 'never':
      case 'always':
        $this->applyStrategy = $strategy;
        break;
      default:
        throw new DomainException(pht('Unsupported patch strategy.'));
    }
    return $this;
  }

  public function setMinimumSeverity($severity) {
    $this->minimumSeverity = $severity;
    return $this;
  }

  /**
   * @var string[] $paths
   */
  public function setPaths(array $paths) {
    $this->paths = $paths;
    return $this;
  }

  /**
   * @return string[]
   */
  public function getPaths() {
    return $this->paths;
  }

  public function setPathChangedLines($path, $changed_lines) {
    $this->changedLines[$path] = $changed_lines;
    return $this;
  }

  /**
   * If true, we'll hide low-severity messages on lines that were not changed.
   *
   * See note in ArcanistLintWorkflow about hiding low-severity messages.
   */
  public function setIsLowNoiseMode(bool $low_noise) {
    $this->lowNoiseMode = $low_noise;
    return $this;
  }

  public function getIsLowNoiseMode() {
    return $this->lowNoiseMode;
  }

  public function setOverrideEngineClass(?string $class) {
    $this->overrideEngineClass = $class;
    return $this;
  }

  public function setRenderer(ArcanistLintRenderer $renderer) {
    $this->renderer = $renderer;
    return $this;
  }

  /** @return ArcanistLintRenderer */
  private function getRenderer() {
    if ($this->renderer === null) {
      $this->renderer = new ArcanistConsoleLintRenderer();
    }
    return $this->renderer;
  }

  /**
   * @return int RESULT_OKAY, RESULT_WARNINGS or RESULT_ERRORS
   *
   * @task lint
   * @task render
   * @task apply
   * @task amend
   */
  public function execute() {

    $workflow = $this->workflow;
    $workflow->prepareLintExecutor($this);
    $this->workingCopy = $workflow->getWorkingCopyIdentity();

    $repository_api = $this->workflow->getRepositoryAPI();
    if (!$repository_api->supportsAmend()) {
      $this->shouldAmendChanges = false;
    }

    $engine = $this->newLintEngine();

    $engine->setMinimumSeverity($this->minimumSeverity);

    $engine->setPaths($this->paths);
    if ($this->lowNoiseMode) {
      foreach ($this->changedLines as $path => $changed) {
        $engine->setPathChangedLines($path, $changed);
      }
    }

    $failed = null;
    try {
      $engine->run();
    } catch (Throwable $ex) {
      $failed = $ex;
    }

    $results = $engine->getResults();

    $wrote_to_disk = false;

    $renderer = $this->getRenderer();
    if (!$renderer->supportsPatching()) {
      $this->setApplyPatchStrategy('never');
    }

    $all_autofix = true;

    if ($failed) {
      $renderer->handleException($failed);
    }

    $renderer->willRenderResults();

    foreach ($results as $result) {
      if (!$result->getMessages()) {
        continue;
      }

      $result_all_autofix = $result->isAllAutofix();
      if (!$result_all_autofix) {
        $all_autofix = false;
      }

      $renderer->renderLintResult($result);

      if ($this->applyStrategy !== 'never' && $result->isPatchable()) {

        $patcher = ArcanistLintPatcher::newFromArcanistLintResult($result);

        if ($this->applyStrategy === 'prompt' && !$result_all_autofix) {
          $old_file = $result->getFilePathOnDisk();
          if (!Filesystem::pathExists($old_file)) {
            $old_file = null;
          }

          $new_file = new TempFile();
          $new = $patcher->getModifiedFileContent();
          Filesystem::writeFile($new_file, $new);

          $apply = $renderer->promptForPatch($result, $old_file, $new_file);
        } else {
          $apply = true;
        }

        if ($apply) {
          $patcher->writePatchToDisk();
          $wrote_to_disk = true;
        }
      }
    }

    $renderer->didRenderResults();

    if ($wrote_to_disk && $this->shouldAmendChanges) {
      if ($this->shouldAmendWithoutPrompt ||
          ($this->shouldAmendAutofixesWithoutPrompt && $all_autofix)) {
        $console = PhutilConsole::getConsole();

        $console->writeOut(
          "<bg:yellow>** %s **</bg> %s\n",
          pht('LINT NOTICE'),
          pht('Automatically amending HEAD with lint patches.'));
        $amend = true;
      } else {
        $amend = phutil_console_confirm(
          pht('Amend HEAD with lint patches?'),
          false);
      }

      if ($amend) {
        if ($repository_api instanceof ArcanistGitAPI) {
          // Add the changes to the index before amending
          $repository_api->execxLocal('add -u');
        }

        $repository_api->amendCommit();
      } else {
        throw new ArcanistUsageException(
          pht(
            'Sort out the lint changes that were applied to the working '.
            'copy and relint.'));
      }
    }

    $unresolved = array();
    $has_warnings = false;
    $has_errors = false;

    foreach ($results as $result) {
      foreach ($result->getMessages() as $message) {
        if (!$message->isPatchApplied()) {
          if ($message->isError()) {
            $has_errors = true;
          } else if ($message->isWarning()) {
            $has_warnings = true;
          }
          $unresolved[] = $message;
        }
      }
    }
    $this->unresolvedMessages = $unresolved;

    // Take the most severe lint message severity and use that
    // as the result code.
    if ($has_errors) {
      $result_code = self::RESULT_ERRORS;
    } else if ($has_warnings) {
      $result_code = self::RESULT_WARNINGS;
    } else {
      $result_code = self::RESULT_OKAY;
    }

    $renderer->renderResultCode($result_code);

    return $result_code;
  }

  /**
   * Build a new lint engine for the current working copy.
   *
   * @return ArcanistLintEngine Constructed engine.
   */
  public function newLintEngine() {
    $working_copy = $this->workingCopy;

    $engine_class = null;

    if ($this->overrideEngineClass) {
      $engine_class = $this->overrideEngineClass;
    }

    if (!$engine_class) {
      $engine_class = $this->workflow->getConfigFromAnySource('lint.engine');
    }

    if (!$engine_class) {
      if (Filesystem::pathExists($working_copy->getProjectPath('.arclint'))) {
        $engine_class = ArcanistConfigurationDrivenLintEngine::class;
      }
    }

    if (!$engine_class) {
      throw new ArcanistNoEngineException(
        pht(
          "No lint engine is configured for this project. Create an '%s' ".
          "file, or configure an advanced engine with '%s' in '%s'.",
          '.arclint',
          'lint.engine',
          '.arcconfig'));
    }

    $base_class = ArcanistLintEngine::class;
    if (!class_exists($engine_class) ||
        !is_subclass_of($engine_class, $base_class)) {
      throw new ArcanistUsageException(
        pht(
          'Configured lint engine "%s" is not a subclass of "%s", but must be.',
          $engine_class,
          $base_class));
    }

    $engine = newv($engine_class, array())
      ->setWorkingCopy($working_copy)
      ->setConfigurationProvider($this->workflow);

    return $engine;
  }

  public function getUnresolvedMessages() {
    return $this->unresolvedMessages;
  }

}
