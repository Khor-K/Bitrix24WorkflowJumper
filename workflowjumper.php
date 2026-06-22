<?php
namespace Khor\BpTools;

use Bitrix\Main\Loader;

/**
 * Принудительный переход выполнения статусного БП на произвольную активити.
 * Только публичный API движка + прямая запись публичных свойств активити.
 * Логика выверена по ядру bizproc 24.350.0. Не поддерживается вендором — тестировать на своих шаблонах.
 */
class WorkflowJumper
{
    /** Продолжить БП $workflowId с активити $activityName (Name из шаблона) */
    public static function continueByWorkflow(string $workflowId, string $activityName): void
    {
        \Bitrix\Main\Loader::includeModule('bizproc');
        $runtime = \CBPRuntime::GetRuntime();
        $runtime->StartRuntime();
    
        $wf = $runtime->GetWorkflow($workflowId);
    
        $target = $wf->getActivityByName($activityName);
        if (!$target) {
            throw new \Exception("Активити '{$activityName}' не найдена в БП {$workflowId}");
        }
        $root = $target->getRootActivity();
        if (!($root instanceof \CBPStateMachineWorkflowActivity)) {
            throw new \Exception('Это не статусный БП');
        }
        $state = self::findStateAncestor($target);
    
        self::interruptWaits($workflowId, $root);
        self::resetSubtree($root);
        if ($state) {
            $runtime->GetService('StateService')->SetState(
                $workflowId,
                ['STATE' => $state->getName(), 'TITLE' => $state->Title, 'PARAMETERS' => []],
                false
            );
        }
        self::activatePathTo($target);
    
        $wf->executeActivity($target);
        $wf->resume();                                   // докручивает вперёд, сохраняет + снимает лок
    
        // --- самолечение: статус, вставший на ожидание команд, должен принимать команды ---
        if (self::normalizeRestingStates($root)) {
            $wf->getPersister()->SaveWorkflow($root, true);   // перезаписать исправленное дерево
        }
    }
    
    /**
     * После resume(): если активный статус ждёт команды (ни одна ветка не выполняется),
     * но isListenTrigerred завис в true — снимаем его, иначе команды этого статуса мертвы.
     * Ветку, которая реально выполняется и ждёт внутреннее событие, не трогаем — там true легитимен.
     */
    private static function normalizeRestingStates(\CBPActivity $root): bool
    {
        $changed = false;
        $walk = function (\CBPActivity $a) use (&$walk, &$changed) {
            if (
                property_exists($a, 'isListenTrigerred')
                && $a->executionStatus === \CBPActivityExecutionStatus::Executing
                && $a->isListenTrigerred === true
            ) {
                $branchRunning = false;
                foreach ($a->collectNestedActivities() as $child) {
                    if ($child instanceof \CBPEventDrivenActivity
                        && $child->executionStatus === \CBPActivityExecutionStatus::Executing) {
                        $branchRunning = true;   // ветка реально выполняется — флаг легитимен
                        break;
                    }
                }
                if (!$branchRunning) {
                    $a->isListenTrigerred = false;
                    $changed = true;
                }
            }
            foreach ($a->collectNestedActivities() as $child) {
                $walk($child);
            }
        };
        $walk($root);
        return $changed;
    }

    /** Удобный вход: (документ + имя шаблона) -> workflowId -> переход */
    public static function continueByDocument(array $documentId, string $templateName, string $activityName): void
    {
        Loader::includeModule('bizproc');
        foreach (\CBPDocument::getActiveStates($documentId) as $st) {
            $tpl = \CBPWorkflowTemplateLoader::GetList([], ['ID' => (int)$st['TEMPLATE_ID']], false, false, ['ID','NAME'])->Fetch();
            if ($tpl && $tpl['NAME'] === $templateName) {
                self::continueByWorkflow($st['ID'], $activityName);
                return;
            }
        }
        throw new \Exception('Активного экземпляра БП для документа/шаблона нет');
    }

    // ---------- helpers ----------

    private static function findStateAncestor(\CBPActivity $a): ?\CBPActivity
    {
        for ($p = $a->parent; $p !== null; $p = $p->parent) {
            if ($p instanceof \CBPStateActivity) return $p;
        }
        return null;
    }

    /** Наш аналог protected reInitialize(): рекурсивно в Initialized */
    private static function resetSubtree(\CBPActivity $a): void
    {
        $a->executionStatus = \CBPActivityExecutionStatus::Initialized;
        $a->executionResult = \CBPActivityExecutionResult::None;
    
        // Активити с семантикой «ждать одно из событий» держат флаг срабатывания + список подписок.
        // reInitialize() ядра их сбрасывает, но он protected и мы его не зовём — делаем сами,
        // иначе Execute() переподпишет события, а stale-флаг заглушит подписчика
        // (…EventActivitySubscriber::OnExternalEvent, проверка !isListenTrigerred).
        if (property_exists($a, 'isListenTrigerred')) {
            $a->isListenTrigerred = false;
        }
        if (property_exists($a, 'arActivityState')) {
            $a->arActivityState = [];
        }
        if ($a instanceof \CBPStateActivity) {
            $a->SetNextStateName('');
        }
    
        foreach ($a->collectNestedActivities() ?: [] as $child) {
            self::resetSubtree($child);
        }
    }

    /**
     * Делает $activity «текущим листом»: вверх до корня —
     * предыдущих соседей-последовательности в Closed, предков в Executing,
     * предок подписывается на ClosedEvent ребёнка.
     */
    private static function activatePathTo(\CBPActivity $activity): void
    {
        $parent = $activity->parent;
        if ($parent === null) return;

        // соседей помечаем Closed только если предок ведёт детей последовательно
        if ($parent instanceof \CBPSequenceActivity) {     // покрывает EventDriven и StateInitialization
            $children = $parent->collectNestedActivities();
            $idx = self::indexOf($children, $activity);
            for ($i = 0; $i < $idx; $i++) {
                $children[$i]->executionStatus = \CBPActivityExecutionStatus::Closed;
                $children[$i]->executionResult = \CBPActivityExecutionResult::Succeeded;
            }
        }
        if ($parent instanceof \CBPStateActivity) {
            // true только для committed-ветки (event-driven). Для инициализации/входа — false,
            // иначе статус, встав на ожидание команд, молча их игнорирует
            // (CBPStateEventActivitySubscriber::OnExternalEvent, stateactivity.php:427).
            $parent->isListenTrigerred = ($activity instanceof \CBPEventDrivenActivity);
        }

        $parent->executionStatus = \CBPActivityExecutionStatus::Executing;

        $activity->removeStatusChangeHandler(\CBPActivity::ClosedEvent, $parent);  // без дублей
        $activity->addStatusChangeHandler(\CBPActivity::ClosedEvent, $parent);

        self::activatePathTo($parent);
    }

    private static function indexOf(array $children, \CBPActivity $needle): int
    {
        foreach ($children as $i => $c) {
            if ($c === $needle) return $i;
        }
        throw new \Exception('target не найден среди детей родителя');
    }

    private static function interruptWaits(string $workflowId, \CBPActivity $root): void
    {
        \CBPTaskService::DeleteByWorkflow($workflowId, \CBPTaskStatus::Running);  // согласования/доп.инфо
        $root->arEventsMap = [];   // снять подписки на внешние события и таймеры (станут no-op)
    }

    public static function debug(string $workflowId, string $eventName, array $params = []): void
    {
        \Bitrix\Main\Loader::includeModule('bizproc');
        $runtime = \CBPRuntime::GetRuntime();
        $runtime->StartRuntime();
    
        echo "state exists: " . (\CBPStateService::exists($workflowId) ? 'Y' : 'N') . "\n";
    
        $wf = $runtime->GetWorkflow($workflowId);
        $rp = new \ReflectionProperty(\CBPWorkflow::class, 'rootActivity');
        $rp->setAccessible(true);
        /** @var \CBPActivity $root */
        $root = $rp->getValue($wf);
    
        echo "workflowStatus: " . \CBPWorkflowStatus::Out($root->GetWorkflowStatus())
           . " | root exec: " . \CBPActivityExecutionStatus::Out($root->executionStatus) . "\n\n";
    
        echo "=== arEventsMap (что РЕАЛЬНО подписано на внешние события) ===\n";
        foreach ($root->arEventsMap as $name => $handlers) {
            foreach ((array)$handlers as $h) {
                $line = "  [{$name}] -> " . get_class($h);
                if ($h instanceof \CBPStateEventActivitySubscriber) {
                    $re = new \ReflectionProperty(\CBPStateEventActivitySubscriber::class, 'eventDrivenActivity');
                    $re->setAccessible(true);
                    $st = $re->getValue($h)->parent;
                    $line .= " | state={$st->getName()} exec=" . \CBPActivityExecutionStatus::Out($st->executionStatus)
                           . " isListenTrigerred=" . var_export($st->isListenTrigerred, true);
                }
                echo $line . "\n";
            }
        }
        echo "\nВАШ eventName='{$eventName}' подписан: "
           . (array_key_exists($eventName, $root->arEventsMap) ? 'ДА' : '>>> НЕТ <<<') . "\n";
        echo "В \$params передан User: " . (isset($params['User']) ? $params['User'] : '>>> НЕТ <<<') . "\n\n";
    
        echo "=== Дерево: что сейчас Executing (где БП реально стоит) ===\n";
        self::dumpTree($root, 0);
    }
    
    private static function dumpTree(\CBPActivity $a, int $depth): void
    {
        // показываем только активные ветки + листья-ожидания, чтобы не утонуть
        $st = $a->executionStatus;
        $isWait = ($a instanceof \CBPHandleExternalEventActivity)
            || (method_exists($a, 'GetEventActivity'))
            || in_array(get_class($a), ['CBPApproveActivity','CBPReviewActivity','CBPRequestInformationActivity','CBPDelayActivity'], true);
    
        if ($st === \CBPActivityExecutionStatus::Executing || $isWait) {
            $extra = '';
            if ($a instanceof \CBPStateActivity) {
                $extra .= " isListenTrigerred=" . var_export($a->isListenTrigerred, true);
            }
            try { if (!empty($a->Permission)) $extra .= " Permission=" . json_encode($a->Permission, JSON_UNESCAPED_UNICODE); } catch (\Throwable $e) {}
            echo str_repeat('  ', $depth) . "{$a->getName()} [" . get_class($a) . "] "
               . \CBPActivityExecutionStatus::Out($st) . $extra . "\n";
        }
        foreach ($a->collectNestedActivities() as $c) {
            self::dumpTree($c, $depth + 1);
        }
    }
}
