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
    public static function continueByWorkflow(string $workflowId, string $targetActivityName): void
    {
        \Bitrix\Main\Loader::includeModule('bizproc');
        $runtime = \CBPRuntime::GetRuntime();
        $runtime->StartRuntime();

        $wf = $runtime->GetWorkflow($workflowId);          // лочит инстанс
        try {
            $target = $wf->getActivityByName($targetActivityName);
            if (!$target) {
                throw new \Exception("Активити '{$targetActivityName}' не найдена");
            }
            $root = $target->getRootActivity();
            if (!($root instanceof \CBPStateMachineWorkflowActivity)) {
                throw new \Exception('Не статусный БП');
            }
            $state = self::findStateAncestor($target);

            \CBPTaskService::DeleteByWorkflow($workflowId, \CBPTaskStatus::Running);  // снять текущие задания
            self::pristineReset($root);                                              // дерево -> чистое, без дублей обработчиков

            if ($state) {                                                            // статус в карточку (это делает CBPStateActivity::Execute, а мы его минуем)
                $runtime->GetService('StateService')->SetState(
                    $workflowId,
                    ['STATE' => $state->getName(), 'TITLE' => $state->Title, 'PARAMETERS' => []],
                    false
                );
            }

            self::activatePathTo($target);        // прошлое до X -> Closed; путь до X -> Executing; обработчики (по одному, чисто)
            $wf->executeActivity($target);         // X -> в очередь на выполнение
            $wf->resume();                         // X и всё после — штатно, до следующей остановки или конца
        } catch (\Throwable $e) {
            self::forceUnlock($workflowId);
            throw $e;
        }
    }

    /** Делает X "текущим листом, готовым к выполнению": предыдущих соседей-последовательности -> Closed,
     *  предков -> Executing, предок слушает ClosedEvent ребёнка. Дерево уже очищено pristineReset, поэтому без дублей. */
    private static function activatePathTo(\CBPActivity $activity): void
    {
        $parent = $activity->parent;
        if ($parent === null) return;

        if ($parent instanceof \CBPSequenceActivity) {     // Sequence/EmptyBlock/StateInit/EventDriven/IfElseBranch
            $children = $parent->collectNestedActivities();
            $idx = self::indexOf($children, $activity);
            for ($i = 0; $i < $idx; $i++) {                // пройденные соседи — Closed, БЕЗ выполнения
                $children[$i]->executionStatus = \CBPActivityExecutionStatus::Closed;
                $children[$i]->executionResult = \CBPActivityExecutionResult::Succeeded;
            }
        }
        if ($parent instanceof \CBPStateActivity) {        // committed-ветка? тогда статус "уже выбрал команду"
            $parent->isListenTrigerred = ($activity instanceof \CBPEventDrivenActivity);
        }

        $parent->executionStatus = \CBPActivityExecutionStatus::Executing;
        $activity->addStatusChangeHandler(\CBPActivity::ClosedEvent, $parent);

        self::activatePathTo($parent);
    }

    /** Дерево -> "как из шаблона": сбрасывает исполнительное состояние, сохраняя структуру/конфиг/данные/activated. */
    private static function pristineReset(\CBPActivity $a): void
    {
        $a->executionStatus = \CBPActivityExecutionStatus::Initialized;
        $a->executionResult = \CBPActivityExecutionResult::None;
        $a->arEventsMap = [];
        self::setPrivate(\CBPActivity::class, 'arStatusChangeHandlers', $a, []);   // <- убирает дубли (причина "дважды/пропуски")

        if ($a instanceof \CBPStateActivity)  { $a->isListenTrigerred = false; $a->arActivityState = []; $a->SetNextStateName(''); }
        if ($a instanceof \CBPListenActivity) { $a->isListenTrigerred = false; $a->arActivityState = []; }
        if ($a instanceof \CBPHandleExternalEventActivity) { self::setPrivate(\CBPHandleExternalEventActivity::class, 'isInEventActivityMode', $a, false); }
        if ($a instanceof \CBPParallelActivity)            { self::setPrivate(\CBPParallelActivity::class, 'isExecuting', $a, false); }

        foreach ($a->collectNestedActivities() ?: [] as $child) {
            self::pristineReset($child);
        }
    }

    private static function findStateAncestor(\CBPActivity $a): ?\CBPActivity
    {
        for ($p = $a->parent; $p !== null; $p = $p->parent) { if ($p instanceof \CBPStateActivity) return $p; }
        return null;
    }
    private static function indexOf(array $children, \CBPActivity $needle): int
    {
        foreach ($children as $i => $c) { if ($c === $needle) return $i; }
        throw new \Exception('дочерний узел не найден');
    }
    private static function setPrivate(string $class, string $prop, object $obj, $value): void
    {
        $p = new \ReflectionProperty($class, $prop); $p->setAccessible(true); $p->setValue($obj, $value);
    }
    private static function forceUnlock(string $workflowId): void
    {
        global $DB;
        $DB->Query("UPDATE b_bp_workflow_instance SET OWNER_ID=NULL, OWNED_UNTIL=NULL WHERE ID='".$DB->ForSql($workflowId)."'");
    }
}
