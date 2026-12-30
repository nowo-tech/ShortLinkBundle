# Code inventory — 100% traceability

**Baseline spec**: [`spec.md`](spec.md)  
**Package**: `nowo-tech/short-link-bundle`  
**Last audited**: 2026-12-30 (Unreleased; settings port and form dialog mapped)

Scope: every file under `src/`. Audit command: `find src -type f | wc -l` → **178**.

| Source file | Spec section | Requirement IDs |
| --- | --- | --- |
| `src/Application/Click/ClickPayload.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Application/Click/ClickRecorder.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Application/Click/RedirectDecision.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Application/Click/RedirectResolver.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Application/CodeGenerator.php` | Codes | FR-CODE-001, FR-CODE-002 |
| `src/Application/Default/BuiltInCodeBlocklist.php` | Codes | FR-CODE-001, FR-CODE-002 |
| `src/Application/Default/BuiltInUserAgentClassifier.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Application/Default/ConfigDenylist.php` | Target guard | FR-TARGET-001, FR-GUARD-001 |
| `src/Application/Default/ConfigQuota.php` | Quota | FR-QUOTA-001, FR-SETTINGS-001 |
| `src/Application/Default/ConfigReservedCodes.php` | Codes | FR-CODE-001, FR-CODE-002 |
| `src/Application/Default/NullCountryResolver.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Application/Default/SingleTenantContext.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Application/Default/UnlimitedCustomCodeLimiter.php` | Custom codes | FR-CODE-003 |
| `src/Application/Guard/ChainTargetGuard.php` | Target guard | FR-TARGET-001, FR-GUARD-001 |
| `src/Application/Guard/DenylistGuard.php` | Target guard | FR-TARGET-001, FR-GUARD-001 |
| `src/Application/Guard/OwnHostGuard.php` | Target guard | FR-GUARD-002 |
| `src/Application/Guard/SelfLoopGuard.php` | Target guard | FR-TARGET-001, FR-GUARD-001 |
| `src/Application/HostTransactionLostException.php` | Concurrency | FR-CONCURRENCY-001 |
| `src/Application/ManagerSettings.php` | Manager | FR-MANAGE-001, FR-BULK-001, FR-ACCESS-001, FR-QUOTA-001 |
| `src/Application/QuotaReader.php` | Quota | FR-QUOTA-002 |
| `src/Application/QuotaUsage.php` | Quota | FR-QUOTA-002 |
| `src/Application/ShortLinkManager.php` | Manager | FR-MANAGE-001, FR-BULK-001, FR-ACCESS-001, FR-QUOTA-001 |
| `src/Application/ShortUrlBuilderInterface.php` | Short URLs | FR-URL-001 |
| `src/Application/Store/ActiveBatch.php` | Retention and recheck | FR-RETENTION-001 |
| `src/Application/Store/ClickStoreInterface.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Application/Store/ShortLinkStoreInterface.php` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Application/Store/StoredLink.php` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/DependencyInjection/Compiler/ShortLinkCommitTrackingPass.php` | Concurrency | FR-CONCURRENCY-001, FR-WIRING-001 |
| `src/DependencyInjection/Compiler/ShortLinkCompilerPass.php` | Configuration and wiring | FR-CONFIG-001, FR-CONFIG-002, FR-WIRING-001 |
| `src/DependencyInjection/Compiler/TwigPathsPass.php` | Configuration and wiring | FR-CONFIG-001, FR-WIRING-001 |
| `src/DependencyInjection/ConfigNodes.php` | Configuration and wiring | FR-CONFIG-001, FR-CONFIG-002, FR-WIRING-001 |
| `src/DependencyInjection/Configuration.php` | Configuration and wiring | FR-CONFIG-001, FR-CONFIG-002, FR-WIRING-001 |
| `src/DependencyInjection/NowoShortLinkExtension.php` | Configuration and wiring | FR-CONFIG-001, FR-CONFIG-002, FR-WIRING-001 |
| `src/Domain/Event/ShortLinkClickedEvent.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Domain/Event/ShortLinkCreatedEvent.php` | Events | FR-EVENT-001 |
| `src/Domain/Event/ShortLinkDeletedEvent.php` | Events | FR-EVENT-001 |
| `src/Domain/Event/ShortLinkStateChangedEvent.php` | Events | FR-EVENT-001 |
| `src/Domain/Event/ShortLinkTargetRefusedEvent.php` | Events | FR-EVENT-001 |
| `src/Domain/Event/ShortLinkUpdatedEvent.php` | Events | FR-EVENT-001 |
| `src/Domain/Exception/AccessDeniedException.php` | Errors | FR-ERROR-001 |
| `src/Domain/Exception/CodeAttemptsExceededException.php` | Custom codes | FR-CODE-003, FR-ERROR-001 |
| `src/Domain/Exception/CodeReservedException.php` | Errors | FR-ERROR-001 |
| `src/Domain/Exception/CodeTakenException.php` | Errors | FR-ERROR-001 |
| `src/Domain/Exception/InvalidShortLinkArgumentException.php` | Errors | FR-ERROR-001 |
| `src/Domain/Exception/QuotaExceededException.php` | Errors | FR-ERROR-001 |
| `src/Domain/Exception/ShortLinkExceptionInterface.php` | Errors | FR-ERROR-001 |
| `src/Domain/Exception/ShortLinkNotFoundException.php` | Errors | FR-ERROR-001 |
| `src/Domain/Exception/TargetRefusedException.php` | Errors | FR-ERROR-001 |
| `src/Domain/Model/ActorRef.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/ClickDimension.php` | Statistics | FR-STATS-001 |
| `src/Domain/Model/ClickWriteMode.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Domain/Model/ClientIpPrefix.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Domain/Model/CountryCode.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Domain/Model/CreateShortLink.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/DailyClicks.php` | Statistics | FR-STATS-001 |
| `src/Domain/Model/DateRange.php` | Statistics | FR-STATS-001 |
| `src/Domain/Model/DimensionClicks.php` | Statistics | FR-STATS-001 |
| `src/Domain/Model/Expiry.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/GuardStage.php` | Target guard | FR-TARGET-001, FR-GUARD-001 |
| `src/Domain/Model/LinkClickTotals.php` | Statistics | FR-STATS-001 |
| `src/Domain/Model/LinkKind.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/LinkMetadata.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/LinkSource.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/LinkTitle.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/PublicBaseUrl.php` | Short URLs | FR-URL-001 |
| `src/Domain/Model/ReferrerHost.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Domain/Model/ResolvedLink.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Domain/Model/ShortCode.php` | Codes | FR-CODE-001, FR-CODE-002 |
| `src/Domain/Model/ShortLinkCountQuery.php` | Usage | FR-USAGE-001, FR-VO-001 |
| `src/Domain/Model/ShortLinkCounts.php` | Usage | FR-USAGE-001, FR-VO-001 |
| `src/Domain/Model/ShortLinkId.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/ShortLinkListQuery.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/ShortLinkPage.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/ShortLinkPermission.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/ShortLinkState.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/ShortLinkView.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/SourceErasureResult.php` | Retention | FR-RETENTION-002, FR-VO-001 |
| `src/Domain/Model/SourceRefPage.php` | Retention | FR-RETENTION-002, FR-VO-001 |
| `src/Domain/Model/SourceRetentionQuery.php` | Retention | FR-RETENTION-002, FR-VO-001 |
| `src/Domain/Model/TargetRefusal.php` | Target guard | FR-TARGET-001, FR-GUARD-001 |
| `src/Domain/Model/TargetUrl.php` | Target guard | FR-TARGET-001, FR-GUARD-001 |
| `src/Domain/Model/TargetVerdict.php` | Target guard | FR-TARGET-001, FR-GUARD-001 |
| `src/Domain/Model/TenantKey.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/Text.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/UpdateShortLink.php` | Value objects | FR-VO-001 |
| `src/Domain/Model/UserAgentFamily.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Domain/Port/ClickCountryResolverInterface.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Domain/Port/CodeBlocklistInterface.php` | Ports | FR-PORT-001 |
| `src/Domain/Port/CustomCodeLimiterInterface.php` | Custom codes | FR-CODE-003, FR-PORT-001 |
| `src/Domain/Port/ReservedCodeProviderInterface.php` | Ports | FR-PORT-001 |
| `src/Domain/Port/ShortLinkAccessInterface.php` | Ports | FR-PORT-001 |
| `src/Domain/Port/ShortLinkIdGeneratorInterface.php` | Ports | FR-PORT-001 |
| `src/Domain/Port/ShortLinkQuotaInterface.php` | Ports | FR-PORT-001 |
| `src/Domain/Port/ShortLinkTenantContextInterface.php` | Ports | FR-PORT-001 |
| `src/Domain/Port/TargetDenylistInterface.php` | Ports | FR-PORT-001 |
| `src/Domain/Port/TargetGuardInterface.php` | Ports | FR-PORT-001 |
| `src/Domain/Port/TenantLockInterface.php` | Ports | FR-PORT-001 |
| `src/Domain/Port/TransientFailureDetectorInterface.php` | Concurrency | FR-CONCURRENCY-001 |
| `src/Domain/Port/UserAgentClassifierInterface.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Domain/Service/ShortLinkEraserInterface.php` | GDPR | FR-GDPR-001 |
| `src/Domain/Service/ShortLinkManagerInterface.php` | Manager | FR-MANAGE-001, FR-BULK-001, FR-ACCESS-001, FR-QUOTA-001 |
| `src/Domain/Service/ShortLinkRetentionInterface.php` | Retention | FR-RETENTION-002, FR-PORT-001 |
| `src/Domain/Service/ShortLinkStatsReaderInterface.php` | Statistics | FR-STATS-001 |
| `src/Domain/Service/ShortLinkUsageReaderInterface.php` | Usage | FR-USAGE-001, FR-PORT-001 |
| `src/Domain/TranslationDomain.php` | Translations | FR-I18N-001 |
| `src/Infrastructure/Console/PurgeCommand.php` | Retention and recheck | FR-RETENTION-001 |
| `src/Infrastructure/Console/RecheckCommand.php` | Retention and recheck | FR-RETENTION-001 |
| `src/Infrastructure/Console/RollupCommand.php` | Retention and recheck | FR-RETENTION-001 |
| `src/Infrastructure/Doctrine/BinaryCollation.php` | Persistence | FR-DB-001, FR-DB-002 |
| `src/Infrastructure/Doctrine/ClickTablesSchemaListener.php` | Statistics | FR-STATS-001 |
| `src/Infrastructure/Doctrine/Entity/ShortLinkRecord.php` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Infrastructure/Doctrine/ShortLinkExactKeyColumns.php` | Persistence | FR-DB-001, FR-DB-003 |
| `src/Infrastructure/Doctrine/ShortLinkMetadataListener.php` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Infrastructure/Guard/OutboundUrlGuardBridge.php` | Target guard | FR-TARGET-001, FR-GUARD-001 |
| `src/Infrastructure/Http/ClickTerminateListener.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Infrastructure/Http/RedirectController.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Infrastructure/Http/ShortLinkConflictListener.php` | Concurrency | FR-CONCURRENCY-001 |
| `src/Infrastructure/Lock/NoTenantLock.php` | Quota | FR-QUOTA-001 |
| `src/Infrastructure/Lock/SymfonyTenantLock.php` | Quota | FR-QUOTA-001 |
| `src/Infrastructure/Messenger/RecordShortLinkClick.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Infrastructure/Messenger/RecordShortLinkClickHandler.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Infrastructure/Persistence/AfterCommitConnection.php` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Infrastructure/Persistence/AfterCommitMiddleware.php` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Infrastructure/Persistence/AfterCommitQueue.php` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Infrastructure/Persistence/AfterCommitQueueResetListener.php` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Infrastructure/Persistence/ClickTables.php` | Statistics | FR-STATS-001 |
| `src/Infrastructure/Persistence/DbalClickMaintenance.php` | Retention and recheck | FR-RETENTION-001 |
| `src/Infrastructure/Persistence/DbalClickStore.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Infrastructure/Persistence/DbalEraser.php` | GDPR | FR-GDPR-001 |
| `src/Infrastructure/Persistence/DbalShortLinkStore.php` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Infrastructure/Persistence/DbalSourceRetention.php` | Retention | FR-RETENTION-002, FR-CONCURRENCY-001 |
| `src/Infrastructure/Persistence/DbalStatsReader.php` | Statistics | FR-STATS-001 |
| `src/Infrastructure/Persistence/DbalTransientFailureDetector.php` | Concurrency | FR-CONCURRENCY-001 |
| `src/Infrastructure/Persistence/DbalUsageReader.php` | Usage | FR-USAGE-001 |
| `src/Infrastructure/RateLimit/RateLimiterCustomCodeLimiter.php` | Custom codes | FR-CODE-003 |
| `src/Infrastructure/Routing/ControllerAttributeRouteLoader.php` | Routes (REQ-SF-004) | FR-ROUTE-001 |
| `src/Infrastructure/Routing/RedirectRouteLoader.php` | Redirect and click log | FR-REDIRECT-001, FR-ROUTE-001 |
| `src/Infrastructure/Routing/ShortUrlBuilder.php` | Short URLs | FR-URL-001 |
| `src/Infrastructure/Security/RoleBasedAccess.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Uid/UuidV7IdGenerator.php` | Value objects | FR-VO-001 |
| `src/NowoShortLinkBundle.php` | Bundle | FR-BUNDLE-001 |
| `src/Presentation/Controller/ShortLinkUiController.php` | Management UI | FR-UI-001, FR-ACCESS-001, FR-UI-003 |
| `src/Presentation/Csv/StatsCsv.php` | Management UI | FR-UI-001, FR-STATS-001 |
| `src/Presentation/Form/ShortLinkActionType.php` | Management UI | FR-UI-002 |
| `src/Presentation/Form/ShortLinkFilterType.php` | Management UI | FR-UI-002 |
| `src/Presentation/Form/ShortLinkType.php` | Management UI | FR-UI-002 |
| `src/Presentation/Form/StatsRangeType.php` | Management UI | FR-UI-002 |
| `src/Presentation/Routing/UiRouteLoader.php` | Management UI | FR-UI-001 |
| `src/Presentation/View/DailyChart.php` | Management UI | FR-UI-001 |
| `src/Presentation/View/ShortLinkPages.php` | Management UI | FR-UI-001 |
| `src/Presentation/View/ShortLinkRow.php` | Management UI | FR-UI-001 |
| `src/Resources/config/doctrine-mapping/README.md` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Resources/config/doctrine-mapping/ShortLinkRecord.orm.xml` | Persistence | FR-DB-001, FR-DB-002, FR-EVENT-001 |
| `src/Resources/config/routes/redirect.php` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Resources/config/routes/ui.php` | Management UI | FR-UI-001 |
| `src/Resources/translations/NowoShortLinkBundle.de.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoShortLinkBundle.en.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoShortLinkBundle.es.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoShortLinkBundle.fr.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoShortLinkBundle.it.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoShortLinkBundle.nl.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoShortLinkBundle.pt.yaml` | Translations | FR-I18N-001 |
| `src/Resources/views/redirect/not_found.html.twig` | Redirect and click log | FR-REDIRECT-001, FR-CLICK-001 |
| `src/Resources/views/ui/_form_dialog.html.twig` | Management UI | FR-UI-003 |
| `src/Resources/views/ui/_form_fragment.html.twig` | Management UI | FR-UI-003 |
| `src/Resources/views/ui/_quota_full.html.twig` | Management UI | FR-UI-003, FR-QUOTA-002 |
| `src/Resources/views/ui/form.html.twig` | Management UI | FR-UI-001, FR-UI-002 |
| `src/Resources/views/ui/list.html.twig` | Management UI | FR-UI-001 |
| `src/Resources/views/ui/stats.html.twig` | Management UI | FR-UI-001 |
| `src/Settings/ClickRetention.php` | Runtime settings | FR-SETTINGS-001 |
| `src/Settings/ClickRetentionBounds.php` | Runtime settings | FR-SETTINGS-001 |
| `src/Settings/ConfiguredShortLinkConfigProvider.php` | Runtime settings | FR-SETTINGS-001 |
| `src/Settings/ConfiguredValueHelp.php` | Runtime settings | FR-SETTINGS-001 |
| `src/Settings/InstanceSettingsShortLinkConfigProvider.php` | Runtime settings | FR-SETTINGS-001 |
| `src/Settings/ShortLinkConfig.php` | Runtime settings | FR-SETTINGS-001 |
| `src/Settings/ShortLinkConfigProviderInterface.php` | Runtime settings | FR-SETTINGS-001 |
| `src/Settings/ShortLinkRuntimeSettingsSection.php` | Runtime settings | FR-SETTINGS-001 |
| `src/Settings/ShortLinkSettings.php` | Runtime settings | FR-SETTINGS-001 |

| Total production sources | 178 |
| --- | --- |
