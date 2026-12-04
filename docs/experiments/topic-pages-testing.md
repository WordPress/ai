# Testing Topic Pages in the Site Editor

Use a block theme such as Twenty Twenty-Five. Connect a text-generation provider and enable Topic Pages in Settings → AI.

1. Create a category with at least five published, password-free posts.
2. Open Appearance → Editor → Templates → Add Template → Category Archives → Category (For a specific item). Choose the category. Check that the new template already has the theme’s header, footer, post list, and all three Topic blocks. Because WordPress publishes the new template layout on creation, the public archive immediately shows the Timeline block while Summary and Narrative overview stay empty until generated and published. Existing templates should not be changed automatically.
3. Select Topic Summary. Open Settings → Block → Topic content. Check the category name, then choose Generate. Its private preview should appear in the canvas.
4. Make a template layout adjustment and save it with the toolbar Save button. Open the public archive. The pending Summary must remain private. The Timeline should show real posts.
5. Choose Publish section in Summary’s settings. Refresh the public archive and check the published text.
6. Select Topic Overview and repeat generation and publishing. Its source links should lead to real posts in this category.
7. Regenerate a published section. Check that the archive keeps the previous version. Choose Discard preview and check again.
8. Reload the editor while a private preview exists. Check that the preview remains available for review.
9. Open a shared Category Archives template. Topic blocks should explain that a specific category template is required for generation. A regular post containing a Topic block must also offer no generation controls.
10. Open a template for a different category. Check that its canvas and controls show only that category’s content.
11. Make a source private or password-protected. Check that affected public text disappears. If fewer than five public posts remain, all topic sections should disappear.
12. Open a topic in two editor tabs, generate in one, then try an action in the other. Check the conflict message and Load latest version action. Keyboard focus should return to Generate/Regenerate after loading.
13. Try an unavailable provider. Check that an error appears, buttons become available again, and published text stays intact.
14. Generate and approve text using five posts. Add a sixth post and generate a replacement. Make that extra source private, leaving five public posts. After reopening the template, check that Publish is disabled, the source warning is visible, and valid approved text still appears. Check both cited and uncited withdrawn sources.
15. Change a block’s alignment without saving the template. Publish section must remain available for a valid preview. Publishing text must leave those layout edits unsaved.
16. With a user who can open the Site Editor but cannot manage categories, check that no generation or publishing controls appear and that REST access is refused.
17. Check the interface at a phone-sized width and use the keyboard to reach generation, publishing, and discard actions.

WordPress’s default Editor role cannot open the Site Editor. An administrator can use the UI, provided they also have the required category-management permissions. The REST endpoints continue to check category-management permissions.

## Automated checks

The PHP suite covers source selection, saved versions, permissions, conflicts, rendering, and the timeline in editor responses. The Topic Pages browser tests cover generation and publishing in the Site Editor, the public archive, removal of the category-screen panel, shared-template guidance, ineligible categories, provider failures, invalid previews, failed reads and reload recovery, stale tabs, category switching during a delayed response, numeric and encoded category templates, permission failures, and phone-width controls.

Browser fixtures use deterministic provider responses. They verify the application flow, not the quality of a live model’s writing.
