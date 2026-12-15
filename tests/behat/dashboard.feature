@local @local_hnddashboard
Feature: Hooknot Dashboard opens on the work that matters to each person
  In order to see what needs my attention
  As a learner, a teacher or an administrator
  I need the dashboard to show my own courses and tasks

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | learner1 | Priya     | Sharma   | learner1@example.com |
      | teacher1 | Daniel    | Osei     | teacher1@example.com |
      | both1    | Amara     | Nwosu    | both1@example.com    |
    And the following "courses" exist:
      | fullname                   | shortname | enablecompletion |
      | Workplace Safety Induction | WSI       | 1                |
      | Manual Handling            | MH        | 1                |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | learner1 | WSI    | student        |
      | teacher1 | WSI    | editingteacher |
      | both1    | WSI    | student        |
      | both1    | MH     | editingteacher |
    And the following "activities" exist:
      | activity | name            | course | idnumber | duedate      | assignsubmission_onlinetext_enabled | submissiondrafts | completion |
      | assign   | Risk assessment | WSI    | risk     | ##tomorrow## | 1                                   | 0                | 1          |

  Scenario: The normal Dashboard stays until an administrator switches the new one on
    Given I am logged in as "learner1"
    When I visit "/my/"
    Then ".hnd-workspace" "css_element" should not exist
    And I log out
    And I log in as "admin"
    And I visit "/local/hnddashboard/index.php"
    And I should see "Admin preview · site-wide routing is off"
    And I follow "Dashboard settings"
    And I set the field "Use Hooknot Dashboard for normal Dashboard visits" to "1"
    And I press "Save changes"
    And I log out
    And I log in as "learner1"
    And I visit "/my/"
    And ".hnd-workspace" "css_element" should exist

  Scenario: A learner sees the next activity and only their own courses
    Given the following config values are set as admin:
      | enabled | 1 | local_hnddashboard |
    And I log in as "learner1"
    When I visit "/my/"
    Then I should see "Risk assessment" in the ".hnd-priority" "css_element"
    And I should see "Workplace Safety Induction" in the "#hnd-courses" "css_element"
    And I should not see "Manual Handling" in the ".hnd-workspace" "css_element"
    And I should not see "Waiting to be graded"
    And ".hnd-switch" "css_element" should not exist
    And I click on "Open activity" "link" in the ".hnd-priority" "css_element"
    And I should see "Add submission"

  Scenario: A teacher sees the work waiting to be graded
    Given the following config values are set as admin:
      | enabled | 1 | local_hnddashboard |
    And the following "mod_assign > submissions" exist:
      | assign | user     | onlinetext          |
      | risk   | learner1 | My risk assessment. |
    And I log in as "teacher1"
    When I visit "/my/"
    Then I should see "Waiting to be graded"
    And I should see "Risk assessment" in the ".hnd-grading" "css_element"
    And I should see "1 awaiting grading" in the ".hnd-grading" "css_element"
    And I should not see "What I have completed"

  Scenario: Someone who teaches one course and learns in another can switch between the two
    Given the following config values are set as admin:
      | enabled | 1 | local_hnddashboard |
    And I log in as "both1"
    When I visit "/my/"
    Then I should see "Manual Handling" in the "#hnd-courses" "css_element"
    And I should not see "Workplace Safety Induction" in the "#hnd-courses" "css_element"
    And I click on "Learning" "link" in the ".hnd-switch" "css_element"
    And I should see "Workplace Safety Induction" in the "#hnd-courses" "css_element"
    And I should not see "Manual Handling" in the "#hnd-courses" "css_element"

  Scenario: The dashboard opens with a week and remembers the last period each person chose
    Given the following config values are set as admin:
      | enabled | 1 | local_hnddashboard |
    And I log in as "learner1"
    When I visit "/my/"
    Then "Week" "button" should exist in the ".hnd-period" "css_element"
    And "//button[@value='week' and @aria-pressed='true']" "xpath_element" should exist
    And I should see "Last 7 days" in the ".hnd-completions" "css_element"
    And I press "Month"
    And I should see "Last 4 weeks" in the ".hnd-completions" "css_element"
    And I log out
    And I log in as "learner1"
    And I visit "/my/"
    And "//button[@value='month' and @aria-pressed='true']" "xpath_element" should exist
    And I should see "Last 4 weeks" in the ".hnd-completions" "css_element"
    And I log out
    And I log in as "teacher1"
    And I visit "/my/"
    And "//button[@value='week' and @aria-pressed='true']" "xpath_element" should exist

  @javascript @accessibility
  Scenario Outline: Each workspace meets accessibility standards
    Given the following config values are set as admin:
      | enabled | 1 | local_hnddashboard |
    And the following "mod_assign > submissions" exist:
      | assign | user     | onlinetext          |
      | risk   | learner1 | My risk assessment. |
    And I log in as "<user>"
    When I visit "/local/hnddashboard/index.php"
    Then ".hnd-workspace" "css_element" should be visible
    And the page should meet accessibility standards

    Examples:
      | user     |
      | learner1 |
      | teacher1 |
      | both1    |
      | admin    |

  @javascript
  Scenario: An administrator previews the colours of each page before saving
    Given I log in as "admin"
    When I visit "/admin/settings.php?section=local_hnddashboard"
    Then I should see "Learning" in the ".hnd-palette-preview .hnd-eyebrow" "css_element"
    And I set the field "Preview workspace" to "Teaching"
    And I should see "Teaching" in the ".hnd-palette-preview .hnd-eyebrow" "css_element"

  Scenario: A learner hides a card, moves another and goes back to the standard layout
    Given I log in as "learner1"
    And the following config values are set as admin:
      | enabled | 1 | local_hnddashboard |
    When I visit "/my/"
    And "#hnd-courses" "css_element" should appear after ".hnd-completions" "css_element"
    And I click on "Arrange cards" "link"
    And I press "Move My courses earlier"
    And I should see "Moved: My courses."
    And I press "Hide What to do next"
    And I should see "Hidden: What to do next."
    And I click on "Done" "link"
    Then "#hnd-courses" "css_element" should appear before ".hnd-completions" "css_element"
    And ".hnd-priority" "css_element" should not exist
    And I should see "Risk assessment" in the ".hnd-agenda" "css_element"
    And I click on "Arrange cards" "link"
    And I press "Show What to do next"
    And I should see "Shown again: What to do next."
    And I press "Back to the standard layout"
    And I should see "Your cards are back in the standard layout."
    And I click on "Done" "link"
    And "#hnd-courses" "css_element" should appear after ".hnd-completions" "css_element"
    And ".hnd-priority" "css_element" should exist

  @javascript
  Scenario: The arrows move a card without leaving the page and the order is kept
    Given the following config values are set as admin:
      | enabled | 1 | local_hnddashboard |
    And I log in as "learner1"
    And I visit "/my/"
    And I click on "Arrange cards" "link"
    When I press "Move My courses earlier"
    Then "#hnd-card-courses" "css_element" should appear before "#hnd-card-completionchart" "css_element"
    And I should not see "Moved: My courses."
    And I reload the page
    And "#hnd-card-courses" "css_element" should appear before "#hnd-card-completionchart" "css_element"

  Scenario: The administrator can keep the same layout for everyone
    Given the following config values are set as admin:
      | enabled      | 1 | local_hnddashboard |
      | allowarrange | 0 | local_hnddashboard |
    And I log in as "learner1"
    When I visit "/my/"
    Then I should see "My courses"
    And "Arrange cards" "link" should not exist
