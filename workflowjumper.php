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
        foreach ($root->collectNestedActivities() as $state) {
            if (!($state instanceof \CBPStateActivity)) {
                continue;
            }
            if ($state->executionStatus !== \CBPActivityExecutionStatus::Executing || $state->isListenTrigerred !== true) {
                continue;
            }
    
            $branchRunning = false;
            foreach ($state->collectNestedActivities() as $child) {
                if ($child instanceof \CBPEventDrivenActivity
                    && $child->executionStatus === \CBPActivityExecutionStatus::Executing) {
                    $branchRunning = true;   // committed-ветка реально работает — флаг не трогаем
                    break;
                }
            }
            if (!$branchRunning) {
                $state->isListenTrigerred = false;
                $changed = true;
            }
        }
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
        foreach ($a->collectNestedActivities() ?: [] as $child) {
            self::resetSubtree($child);
        }
        if ($a instanceof \CBPStateActivity) {
            $a->isListenTrigerred = false;
            $a->arActivityState = [];
            $a->SetNextStateName('');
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
}
