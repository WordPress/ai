# Testing Topic Pages in the Site Editor

Use a block theme such as Twenty Twenty-Five. Connect a text-generation provider and enable Topic Pages in Settings → AI.

1. Create a category with at least five published, password-free posts.
2. Open Appearance → Editor → Templates → Add Template → Category Archives → Category (For a specific item). Choose the category. Check that the new template already has the theme’s header, footer, post list, and all three Topic blocks. Because WordPress publishes the new template layout on creation, the public archive immediately shows the Timeline block while Summary and Narrative overview stay empty until generated and published. Existing templates should not be changed automatically.
3. Select Topic Summary. Open Settings → Block → Topic content and choose Generate. Check that the private preview appears in the canvas while the public archive hides it.
4. Choose Publish section in Summary’s settings, then refresh the public archive to confirm the published text appears.
5. Select Topic Overview and repeat generation and publishing. Check that its source links lead to real posts in this category.
6. Regenerate a published section, confirm the archive keeps the previous version, then choose Discard preview.
7. Open a shared Category Archives template and a category below five posts. Confirm neither allows generation. Confirm the category edit screen has no Topic Pages controls.
8. Open another eligible category archive and check that its blocks stay isolated to that category while pagination keeps working.
9. Make a source post private or password-protected. Check that affected public text disappears, and if fewer than five public posts remain, all topic blocks disappear.

## Automated checks

The PHP integration suite covers source selection, saved versions, permissions, conflicts, citation validation, templates, and block rendering. The Topic Pages browser tests cover settings toggles, native template creation, generation, publishing, regeneration, discarding previews, category-screen and shared or ineligible template restrictions, category isolation, and archive pagination.

Browser fixtures use deterministic provider responses. They verify the application flow, not the quality of a live model’s writing.
